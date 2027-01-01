"""Old rule engine vs this one on every approved builder rule (owner 23 Dec 2026: a fix that changes what the engine finds
says which saved, paper or tested rules move before it goes live).

    python -m bots.tradegenome_sentinel.strategies.engine_diff <old git rev> [--only-ema] [--days N] [--out file.json]
    python -m bots.tradegenome_sentinel.strategies.engine_diff hours <version_id> [--days N]   (EMA candle mode: why trades moved)

Loads the old strategies/ir_eval.py from git beside this one, runs both over the official window (DATA_FROM to now, with
this engine's warm-up read before it) on each market's stored 1-minute bars, and lists per rule version: trades old /
new, how many are the same (start time, side, entry), and the first few that differ. Signals only: option legs are not
priced (no chain is loaded). Read-only; run it under nice in the work copy, never the live one.
"""
from __future__ import annotations

import argparse
import importlib.util
import json
import subprocess
import sys
import tempfile
import time
from pathlib import Path

from bots.tradegenome_sentinel.strategies import bench, ir_eval, tracker

DAY_MS = 86_400_000


def old_engine(rev: str):
    src = subprocess.run(["git", "-C", str(tracker.REPO), "show", f"{rev}:bots/tradegenome_sentinel/strategies/ir_eval.py"],
                         check=True, capture_output=True, text=True).stdout
    path = Path(tempfile.mkdtemp()) / "ir_eval_old.py"
    path.write_text(src, encoding="utf-8")
    spec = importlib.util.spec_from_file_location("bots.tradegenome_sentinel.strategies.ir_eval_old", path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def exports(folder: Path | None = None) -> list[dict]:
    out = []
    for p in sorted((folder or ir_eval.FOLDER).glob("*.v*.json")):
        try:
            out.append(json.loads(p.read_text(encoding="utf-8")))
        except (OSError, ValueError):
            continue
    return out


def _key(x: dict) -> tuple:
    return x.get("conf_ms"), x.get("side"), str(x.get("entry"))


def _run(mod, ir: dict, mins: dict, since: int) -> list[dict]:
    legs = (ir.get("position") or {}).get("instrument") == "options"
    try:
        return mod.past_ir(ir, mins, since_ms=since, positions=legs)["setups"]
    except Exception as e:  # noqa: BLE001 — one rule's error is reported, the others still run
        return [{"error": str(e)}]


def compare(rev: str, only_ema: bool = False, minutes_of=bench.load_minutes, folder: Path | None = None,
            now_ms: int | None = None, on_row=None, days: int | None = None) -> list[dict]:
    old = old_engine(rev)
    now_ms = now_ms or int(time.time() * 1000)
    start = tracker.ist_midnight_ms(bench.DATA_FROM)
    if days:  # a lighter look: only the last `days` days (plus each market's warm-up)
        start = max(start, now_ms - int(days) * DAY_MS)
    rows, cache = [], {}
    todo = [e for e in exports(folder) if not only_ema or ir_eval.ema_uses(e["ir"])]
    warm = {}
    for e in todo:  # one load per market, far enough back for its slowest EMA
        mk = ir_eval.market_of(e["ir"])
        warm[mk] = max(warm.get(mk, 0), ir_eval.warm_days(e["ir"]))
    for e in sorted(todo, key=lambda x: ir_eval.market_of(x["ir"])):
        ir = e["ir"]
        mk = ir_eval.market_of(ir)
        if mk not in cache:
            cache.clear()  # one market's minutes in memory at a time
            cache[mk] = minutes_of(mk, start - warm[mk] * DAY_MS, now_ms)
        mins = cache[mk]
        a, b = _run(old, ir, mins, start), _run(ir_eval, ir, mins, start)
        ka, kb = [_key(x) for x in a], [_key(x) for x in b]
        same = len(set(ka) & set(kb))
        rows.append({"version_id": e.get("version_id"), "key": ir.get("key"), "name": ir.get("name"), "market": mk,
                     "emas": ir_eval.ema_uses(ir), "old": len(a), "new": len(b), "same": same,
                     "only_old": sorted(set(ka) - set(kb))[:5], "only_new": sorted(set(kb) - set(ka))[:5],
                     "errors": [x["error"] for x in a + b if "error" in x][:2]})
        if on_row:
            on_row(rows[-1])
    return rows


def hours_compare(version_id: int, minutes_of=bench.load_minutes, folder: Path | None = None, now_ms: int | None = None,
                  days: int | None = None, base: str = "all") -> dict:
    """One rule run twice on the same minutes: its EMAs fed every candle (`base`, what engine 3 did) and fed the chart's
    candle mode (engine 4). Every trade that is not in both is listed with what explains it:
    'signal candle dropped' (it formed in the weekend / daily break, which the chart does not draw), 'moved by a candle'
    (the other run trades the same side one candle away), 'first candle after the daily break / weekend',
    'already in a trade' / 'day's limit used' in the other run, 'EMA gap' (the largest gap between the two runs' EMAs at that
    candle, in % of price) for the rest. Read-only."""
    from bots.tradegenome_sentinel.marks import indicators
    e = ir_eval.load(version_id, folder)
    ir = e["ir"]
    mk = ir_eval.market_of(ir)
    now_ms = now_ms or int(time.time() * 1000)
    start = tracker.ist_midnight_ms(bench.DATA_FROM)
    if days:
        start = max(start, now_ms - int(days) * DAY_MS)
    mins = minutes_of(mk, start - ir_eval.warm_days(ir) * DAY_MS, now_ms)
    mode = ir_eval.hours_of(ir)

    def run(hours: str) -> list[dict]:
        keep = ir_eval.hours_of
        ir_eval.hours_of = lambda _ir: hours
        try:
            return bench.priced(ir_eval.past_ir(ir, mins, since_ms=start)["setups"], mk, minutes=mins, ir=ir)
        finally:
            ir_eval.hours_of = keep

    a, b = run(base), run(mode)
    key = lambda x: (x["conf_ms"], x["side"])  # noqa: E731
    ka, kb = {key(x): x for x in a}, {key(x): x for x in b}
    tf = ir_eval.TF_MIN[(ir["setup"][0].get("params") or {}).get("tf", ir.get("tf", "15m"))]
    tz = ir_eval.ZoneInfo(ir["tz"])
    f = {int(t): tuple(float(v) for v in x) for t, x in mins.items()}

    def why(x: dict, other: dict) -> str:
        sig = int(x["conf_ms"]) - tf * ir_eval.MIN
        if not indicators.candle_kept(sig, tf, mode):
            return "signal candle dropped (weekend / daily break)"
        if any(k[1] == x["side"] and abs(k[0] - x["conf_ms"]) <= tf * ir_eval.MIN for k in other):
            return "moved by a candle"
        if not indicators.candle_kept(sig - tf * ir_eval.MIN, tf, mode):
            return "first candle after the daily break / weekend (the cross is measured across the closed hours)"
        day_of = lambda ms: ir_eval.datetime.fromtimestamp(ms / 1000, tz).date()  # noqa: E731
        if any(o["conf_ms"] <= x["conf_ms"] < (o.get("exit_ms") or 0) for o in other.values()):
            return "the other run was already in a trade then"
        if sum(day_of(o["conf_ms"]) == day_of(x["conf_ms"]) and o["conf_ms"] < x["conf_ms"] for o in other.values()) >= int(ir.get("max_trades_per_day", 1)):
            return "the other run had used the day's trade limit on an earlier signal"
        gaps = []
        for etf, n in ir_eval.ema_uses(ir):
            ra = {t: e_ for t, _, e_ in ir_eval.ema_rows(f, sig - etf * ir_eval.MIN, sig + etf * ir_eval.MIN, etf, n, tz, base) if e_}
            rb = {t: e_ for t, _, e_ in ir_eval.ema_rows(f, sig - etf * ir_eval.MIN, sig + etf * ir_eval.MIN, etf, n, tz, mode) if e_}
            both = [(ra[t], rb[t]) for t in ra if t in rb]
            if both:
                gaps.append(f"EMA {n}: {max(abs(p - q) / p for p, q in both) * 100:.3f} %")
        return "EMA gap " + ", ".join(gaps) if gaps else "no EMA value in one run"

    def row(x: dict, other: dict) -> dict:
        return {"conf_ms": x["conf_ms"], "side": x["side"], "r": round(float(x["r"]), 2), "why": why(x, other)}

    same = [k for k in ka if k in kb]
    return {"version_id": version_id, "market": mk, "mode": mode, "base": base,
            "base_trades": len(a), "base_net_r": round(sum(float(x["r"]) for x in a), 2),
            "mode_trades": len(b), "mode_net_r": round(sum(float(x["r"]) for x in b), 2),
            "same_signal": len(same), "same_signal_same_r": sum(round(float(ka[k]["r"]), 4) == round(float(kb[k]["r"]), 4) for k in same),
            "only_base": [row(ka[k], kb) for k in ka if k not in kb], "only_mode": [row(kb[k], ka) for k in kb if k not in ka]}


def main(argv: list[str] | None = None) -> None:
    if argv and argv[0] == "hours":  # engine_diff hours <version_id> [--days N]: why one rule's trades moved (engine 3 → 4)
        hp = argparse.ArgumentParser()
        hp.add_argument("cmd")
        hp.add_argument("version_id", type=int)
        hp.add_argument("--days", type=int)
        h = hp.parse_args(argv)
        r = hours_compare(h.version_id, days=h.days)
        print(json.dumps({k: v for k, v in r.items() if not k.startswith("only_")}, default=str), flush=True)
        for side in ("only_base", "only_mode"):
            from collections import Counter
            print(side, dict(Counter(x["why"].split(":")[0] if x["why"].startswith("EMA gap") else x["why"] for x in r[side])), flush=True)
            for x in r[side]:
                print(f"  {time.strftime('%Y-%m-%d %H:%M', time.gmtime(x['conf_ms'] / 1000))} UTC {x['side']:5} {x['r']:+.2f}R  {x['why']}", flush=True)
        return
    ap = argparse.ArgumentParser()
    ap.add_argument("rev")
    ap.add_argument("--only-ema", action="store_true")
    ap.add_argument("--out")
    ap.add_argument("--days", type=int, help="only the last N days (lighter on a busy machine); default the whole official window")
    a = ap.parse_args(argv)
    def show(r: dict) -> None:  # each rule as soon as it is done (a slow machine shows progress)
        flag = "same" if r["old"] == r["new"] == r["same"] else "CHANGED"
        print(f"{flag:8} v{r['version_id']} {r['key']} ({r['market']}) EMAs {r['emas']}: old {r['old']} new {r['new']} same {r['same']}"
              + (f" errors {r['errors']}" if r["errors"] else ""), flush=True)

    rows = compare(a.rev, a.only_ema, on_row=show, days=a.days)
    if a.out:
        Path(a.out).write_text(json.dumps(rows, indent=1, default=str), encoding="utf-8")


if __name__ == "__main__":
    main(sys.argv[1:])
