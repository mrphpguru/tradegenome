"""The viewer's answers, recorded (doc 92, A1): what every page request returns for one market at one fixed instant,
so a change in HOW the viewer computes (a worker process, saved replay days, shared price values) is proven to change
nothing in WHAT it answers.

    python -m bots.tradegenome_sentinel.viewer.answers record --market cl --out DIR [--days N]
    python -m bots.tradegenome_sentinel.viewer.answers compare A.json.gz B.json.gz
    python -m bots.tradegenome_sentinel.viewer.answers saved-vs-viewer --market cl

`saved-vs-viewer` checks a market's saved past days (viewer/replay_store.py, built by its worker) against the running
viewer that still holds them in memory, day by day over HTTP: no second copy of the market in memory. It needs the
same gated cache file and the same replay code as the running viewer.

`record` starts the market's viewer state without polling CoinDCX or writing the recording (poll=False), freezes the
feed clock just after the newest recorded minute, runs one live build and asks every request a page makes: the
replay days (a spread sample plus the last ones), the live view in each candle mode, scroll-back per timeframe, the
bias, each live day, entry zones and the fixed EMAs. Answers are kept whole (gzip JSON) with one sha256 each.

Only bookkeeping is left out of the comparison (VOLATILE): when a build ran, how long it took and the resumable
check's own state. Every price, row, label, zone and time a page shows is compared.
"""
from __future__ import annotations

import argparse
import gzip
import hashlib
import json
import subprocess
import sys
import time
from datetime import date, datetime, timedelta, timezone
from pathlib import Path

UTC = timezone.utc
VERSION = "answers-0.1"
# bookkeeping, never shown as market content: build times and durations, the resumable checks' own state
VOLATILE = frozenset({"built_at", "seconds", "build_seconds", "reject_seconds", "setup_seconds", "timing", "timings",
                      "timings_x", "verification", "verification_x", "mode", "running_s", "mtf_seconds"})
FEMA = ((60, 200), (900, 200), (3600, 50), (14400, 200))  # (timeframe seconds, length): the chart's fixed EMAs


def canonical(x, top: bool = True):
    """`x` with VOLATILE keys removed at every depth (and the live view's feed status dict), as plain JSON types."""
    if isinstance(x, dict):
        return {str(k): canonical(v, False) for k, v in x.items()
                if k not in VOLATILE and not (k == "status" and isinstance(v, dict))}
    if isinstance(x, (list, tuple)):
        return [canonical(v, False) for v in x]
    if isinstance(x, (datetime, date)):
        return x.isoformat()
    if x is None or isinstance(x, (bool, int, float, str)):
        return x
    return str(x)


def sha(x) -> str:
    return hashlib.sha256(json.dumps(x, sort_keys=True, separators=(",", ":")).encode()).hexdigest()


def sample_days(days: list[str], n: int) -> list[str]:
    """`n` days spread over the history, plus the last three."""
    if len(days) <= n + 3:
        return list(days)
    step = len(days) / n
    picked = {days[int(i * step)] for i in range(n)} | set(days[-3:])
    return sorted(picked)


def collect(state, n_days: int = 12, live_too: bool = True) -> dict[str, object]:
    """Every request a page makes, by a readable key, answered by `state` (viewer/server.py State / MarketState)."""
    from bots.tradegenome_sentinel.data.bars import Timeframe
    from bots.tradegenome_sentinel.live.source import HOURS, HOURS_MARKET
    out: dict[str, object] = {"meta": state.meta()}
    for d in sample_days(state.data_days, n_days):
        out[f"day {d}"] = state.day(date.fromisoformat(d))
        out[f"entryzones {d}"] = state.entryzones(date.fromisoformat(d))
    live = state.live
    if not live_too or live is None or live.snap is None:
        return out
    for h in HOURS:
        out[f"live view {h}"] = live.live_view(h)
    view = live.live_view(HOURS_MARKET)
    before = datetime.fromtimestamp(view["start"], UTC)
    from bots.tradegenome_sentinel.viewer.state import WINDOWS
    for tf in WINDOWS:  # the chart's timeframes
        for h in HOURS:
            out[f"older {tf.label} {h}"] = live.older_bars(tf, before, 300, h)
    out["bias"] = live.bias_view()
    out["record"] = live.record_view([], 90)
    day = datetime.combine((live.gated_end - timedelta(minutes=1)).date(), datetime.min.time(), UTC)
    end = live.snap["asof"]
    while day < end:
        out[f"live day {day.date()}"] = live.day(day, day + timedelta(days=1))
        out[f"entryzones {day.date()}"] = state.entryzones(day.date())
        day += timedelta(days=1)
    for step, n in FEMA:
        for h in HOURS:
            out[f"fema {step} {n} {h}"] = state.fixed_ema(step, n, "close", 0, 2**31, h)
    return out


def build_state(market: str, mode: str = "memory", live_too: bool = True):
    """The market's viewer state as the viewer starts it, without polling or writing: replay layers built (`mode`
    memory: in this process, as before doc 92 step 2; saved: from the saved replay store, its worker run if needed),
    then one live build at a frozen clock 30 s after the newest recorded minute closed."""
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.instrument import profile as ip
    from bots.tradegenome_sentinel.viewer import state as server
    definition.use(definition.LQ05)
    server.REPLAY_IN_MEMORY = mode == "memory"
    if mode == "saved":
        server.SAVED_MARKETS = server.SAVED_MARKETS | {market}
    p = ip.get(market)
    state = server.State(True, poll=False) if p.key == ip.DEFAULT else server.MarketState(True, p, poll=False)
    if state.saved_mode:
        while state.saved is None and state.replay_error is None:
            time.sleep(1)
    else:
        while (state.mtf is None and state.mtf_error is None) or (state.z01 is None and state.z01_error is None):
            time.sleep(1)
    live = state.live
    if live is not None and live_too:
        newest = live.feed_newest_minute() or live.gated_end
        frozen = newest + timedelta(seconds=30)
        live.feed.clock = lambda: frozen
        live.rebuild()
    return state


def record(market: str, out_dir: Path, n_days: int, mode: str = "memory", live_too: bool = True) -> Path:
    """`live_too` False: the past days only (no live build; the cheap check for a change that leaves live alone)."""
    t0 = time.perf_counter()
    state = build_state(market, mode, live_too)
    built = time.perf_counter() - t0
    answers = {k: canonical(v) for k, v in collect(state, n_days, live_too).items()}
    asof = state.live.snap["asof"].strftime("%Y%m%dT%H%M") if live_too and state.live is not None and state.live.snap else "replay"
    try:
        commit = subprocess.run(["git", "rev-parse", "--short", "HEAD"], capture_output=True, text=True,
                                cwd=Path(__file__).parent).stdout.strip()
    except OSError:
        commit = None
    body = {"version": VERSION, "market": market, "asof": asof, "commit": commit, "mode": mode,
            "recorded_at": datetime.now(UTC).isoformat(), "build_seconds": round(built, 1),
            "sha": {k: sha(v) for k, v in answers.items()}, "answers": answers}
    out_dir.mkdir(parents=True, exist_ok=True)
    path = out_dir / f"{market}-{asof}-{mode}-{datetime.now(UTC):%Y%m%dT%H%M%S}.json.gz"
    with gzip.open(path, "wt", encoding="utf-8") as f:
        json.dump(body, f, sort_keys=True)
    return path


def load(path: Path) -> dict:
    with gzip.open(path, "rt", encoding="utf-8") as f:
        return json.load(f)


def first_difference(a, b, path: str = "") -> str | None:
    """Where two answers first differ, as a readable path, or None."""
    if type(a) is not type(b):
        return f"{path or '/'}: {type(a).__name__} vs {type(b).__name__}"
    if isinstance(a, dict):
        for k in sorted(a.keys() | b.keys()):
            if k not in a or k not in b:
                return f"{path}/{k}: only in {'B' if k not in a else 'A'}"
            d = first_difference(a[k], b[k], f"{path}/{k}")
            if d:
                return d
        return None
    if isinstance(a, list):
        if len(a) != len(b):
            return f"{path}: {len(a)} vs {len(b)} items"
        for i, (x, y) in enumerate(zip(a, b)):
            d = first_difference(x, y, f"{path}[{i}]")
            if d:
                return d
        return None
    return None if a == b else f"{path}: {str(a)[:80]!r} vs {str(b)[:80]!r}"


def compare(a: dict, b: dict) -> list[str]:
    """Every answer that differs between two recordings (same market and as-of), with where; empty when identical."""
    if (a["market"], a["asof"]) != (b["market"], b["asof"]):
        return [f"different recordings: {a['market']} {a['asof']} vs {b['market']} {b['asof']}"]
    out = []
    for k in sorted(a["sha"].keys() | b["sha"].keys()):
        if k not in a["sha"] or k not in b["sha"]:
            out.append(f"{k}: only in {'B' if k not in a['sha'] else 'A'}")
        elif a["sha"][k] != b["sha"][k]:
            out.append(f"{k}: {first_difference(a['answers'][k], b['answers'][k])}")
    return out


def saved_vs_viewer(market: str, out=print) -> int:
    """Number of differences between every saved past day of `market` and the running viewer's answer for it."""
    import urllib.request
    from bots.tradegenome_sentinel import appmap
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.viewer import replay_store as rs
    port = store.MARKETS[market].port

    def get(path: str):
        req = urllib.request.Request(appmap.local_url(port, path), headers={"Accept-Encoding": "gzip"})
        raw = urllib.request.urlopen(req, timeout=120).read()
        return json.loads(gzip.decompress(raw) if raw[:2] == b"\x1f\x8b" else raw)

    sets = sorted(p for p in (rs.ROOT / market).iterdir() if p.is_dir() and not p.name.startswith(".")) \
        if (rs.ROOT / market).exists() else []
    if not sets:
        out(f"no saved set for {market}: build one with replay_store build --market {market}")
        return 1
    saved, bad = rs.Saved(sets[-1]), 0
    meta = get("/api/meta")
    if meta["data_days"] != saved.data_days:
        bad += 1
        out(f"data days differ: viewer {len(meta['data_days'])}, saved {len(saved.data_days)}")
    src = saved.source()
    if src is not None and meta["facts_sha256"] != src["facts_sha256"]:
        bad += 1
        out("facts differ (facts_sha256)")
    for d in saved.data_days:
        a, b = canonical(get(f"/api/day?date={d}")), canonical(saved.day(date.fromisoformat(d)))
        if a != b:
            bad += 1
            out(f"{d}: {first_difference(a, b)}")
    out(f"{market}: {len(saved.data_days)} saved days, {bad} difference(s)")
    return bad


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(prog="answers", description=__doc__.split("\n\n")[0])
    sub = ap.add_subparsers(dest="cmd", required=True)
    r = sub.add_parser("record")
    r.add_argument("--market", required=True)
    r.add_argument("--out", required=True, type=Path)
    r.add_argument("--days", type=int, default=12)
    r.add_argument("--mode", choices=("memory", "saved"), default="memory")
    r.add_argument("--replay-only", action="store_true", help="past days only: no live build")
    c = sub.add_parser("compare")
    c.add_argument("a", type=Path)
    c.add_argument("b", type=Path)
    v = sub.add_parser("saved-vs-viewer")
    v.add_argument("--market", required=True)
    args = ap.parse_args(argv)
    if args.cmd == "saved-vs-viewer":
        return 0 if saved_vs_viewer(args.market) == 0 else 1
    if args.cmd == "record":
        path = record(args.market, args.out, args.days, args.mode, not args.replay_only)
        body = load(path)
        print(f"{path}  {len(body['sha'])} answers  as of {body['asof']}  built in {body['build_seconds']} s")
        return 0
    diffs = compare(load(args.a), load(args.b))
    print("identical" if not diffs else "\n".join(diffs))
    return 0 if not diffs else 1


if __name__ == "__main__":
    sys.exit(main())
