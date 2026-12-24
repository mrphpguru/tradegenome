"""Trend lines for the charts (TODO PA-8): the Mark Library's lines, worked out when a candle closes and stored.

One low-priority process (systemd sentinel@chart-lines); it also stores the charts' levels (chart_levels.py). For every market and chart timeframe of config/marks.json ›
trendline › chart it recomputes only the last stretch of candles at that timeframe's close (marks/structure.trend_lines on
the candles every rule reads), keeps the older finished lines, and writes storage/bot-sentinel/chart-lines/
<market>-<tf>.json. A chart only reads that file (speed rule, doc 110 §7): nothing is worked out in a viewer or a request.

A line in the file: side (1 over highs, -1 under lows), known_ms (from when it could be seen), end_ms + ended (broken |
replaced | old, None = still on), touches [[candle ms, price, known ms]], path [[ms, price]] (corners: its ends, its touches
and both sides of every closed gap, so it lies on the same candles as in a test).
"""
from __future__ import annotations

import json
import os
import resource
import sys
import time
from contextlib import contextmanager, nullcontext
from datetime import UTC, datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel import markets
from bots.tradegenome_sentinel.marks import indicators, structure

REPO = Path(__file__).resolve().parents[3]
OUT = REPO / "storage" / "bot-sentinel" / "chart-lines"
VERSION = "chart-lines-1"
MIN, DAY_MS = 60_000, 86_400_000
SETTLE_MS = 20_000  # a closed candle's last minute needs a moment to be stored
EVERY_S = 10
CHUNK_DAYS = 10  # minutes held in memory at a time: a first fill reads most of a year (24 Dec 2026: 726 MB in one piece)


def tfs(market: str) -> list[str]:
    """The timeframes this market's lines are kept for."""
    return indicators.settings("trendline")["chart"]["tfs_by_venue"][markets.get(market).venue]


def path_of(market: str, tf: str) -> Path:
    return OUT / f"{market}-{tf}.json"


def candles(minutes: dict, tf_min: int, lo: int | None = None, hi: int | None = None) -> list[tuple]:
    """[(open ms, o, h, l, c)] of closed market-hours candles on the chart's (UTC) grid, as the library's rules read them.
    lo, hi: the span to cut into candles, when the minutes are a piece of a longer one (else from the first to the last)."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    if not minutes:
        return []
    return [(t, *map(float, c)) for t in ir_eval.grid(min(minutes) if lo is None else lo, max(minutes) + MIN if hi is None else hi, tf_min, ZoneInfo("UTC"))
            if indicators.candle_kept(t, tf_min, "market") and (c := ir_eval.candle(minutes, t, tf_min))]


def candles_of(minutes_of, market: str, spans: dict[int, tuple[int, int]]) -> dict[int, list[tuple]]:
    """{tf_min: candles} for spans {tf_min: (from ms, to ms)}: the same candles as candles() over each whole span, read
    CHUNK_DAYS at a time and only the candles kept. Whole UTC days, so no candle lies across two pieces."""
    size, out = CHUNK_DAYS * DAY_MS, {tf_min: [] for tf_min in spans}
    seen: dict[int, tuple[int, int]] = {}  # first and last stored minute inside each span
    hi = max(b for _, b in spans.values())
    at = min(a for a, _ in spans.values()) // DAY_MS * DAY_MS
    while at < hi:
        piece = minutes_of(market, at, min(at + size, hi))
        for tf_min, (a, b) in spans.items():
            part = {t: v for t, v in piece.items() if a <= t < b}
            if part:
                seen[tf_min] = (seen.get(tf_min, (min(part),))[0], max(part))
                out[tf_min] += candles(part, tf_min, at, at + size)
        at += size
    return {tf_min: [r for r in rows if r[0] >= seen[tf_min][0] and r[0] + tf_min * MIN <= seen[tf_min][1] + MIN] for tf_min, rows in out.items()}


def lines_of(rows: list[tuple], tf_min: int) -> list[dict]:
    st = indicators.settings("trendline")
    got = structure.trend_lines(rows, swing=st["swing"], touches=st["touches"], confirm=st["confirm"], near_atr=st["near_atr"],
                                max_age=st["max_age"], retest_bars=st["retest_bars"])
    t, step, out = [r[0] for r in rows], tf_min * MIN, []
    for ln in got["lines"]:
        last = len(rows) - 1 if ln["end"] is None else ln["end"]
        gaps = {x for k in range(ln["p1"], last) if t[k + 1] - t[k] > step for x in (k, k + 1)}
        at = lambda k: round(structure.line_at(ln, k), 4)  # noqa: E731, B023
        out.append({"side": ln["side"], "known_ms": t[ln["known"]] + step, "end_ms": None if ln["end"] is None else t[last] + step, "ended": ln["ended"],
                    "touches": [[t[k], at(k), t[k + st["swing"]] + step] for k in ln["touches"]],
                    "path": [[t[k], at(k)] for k in sorted({ln["p1"], last, *ln["touches"], *gaps})]})
    return out


def merged(old: list[dict], new: list[dict], exact_from: int) -> list[dict]:
    """Finished older lines stay as they were stored; from exact_from on (a full look-back behind it) the new ones count."""
    keep = [x for x in old if x["end_ms"] is not None and x["end_ms"] < exact_from]
    return keep + [x for x in new if x["end_ms"] is None or x["end_ms"] >= exact_from]


def refresh(market: str, tf: str, tf_min: int, now_ms: int, rows: list[tuple], first: bool) -> dict:
    """The market's file for one timeframe, from candles (rows) that reach at least a full look-back (or, first, the whole kept span)."""
    ch = indicators.settings("trendline")["chart"]
    need = indicators.warm("trendline", int(indicators.settings("trendline")["max_age"]))
    exact = rows[need][0] if len(rows) > need else now_ms
    old = [] if first else json.loads(path_of(market, tf).read_text(encoding="utf-8"))["lines"]
    lines = [x for x in merged(old, lines_of(rows, tf_min), 0 if first else exact) if (x["end_ms"] or now_ms) >= now_ms - ch["keep_days"] * DAY_MS]
    body = {"version": VERSION, "market": market, "tf": tf, "tf_ms": tf_min * MIN, "last_ms": rows[-1][0] + tf_min * MIN if rows else None,
            "swing": indicators.settings("trendline")["swing"], "lines": lines}
    write(path_of(market, tf), body)
    return body


def write(p: Path, body: dict) -> None:
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps(body, separators=(",", ":")), encoding="utf-8")
    os.replace(tmp, p)


def look_back_days(tf_min: int, market: str) -> int:
    """Days of minutes that give a full look-back and as much again, so the stretch that is redone is exact."""
    kind = "india" if markets.get(market).venue == "nse" else "crypto"
    return 2 * indicators.ema_lookback_days(tf_min, int(indicators.settings("trendline")["max_age"]), kind, mark="trendline")


def usable(market: str, tf: str) -> bool:
    try:
        return json.loads(path_of(market, tf).read_text(encoding="utf-8"))["version"] == VERSION
    except (OSError, ValueError, KeyError):
        return False


def memory_mb() -> tuple[int, int]:
    """(resident now, the highest so far) of this process: its own memory, without the page cache its cgroup counts."""
    pages = int(Path("/proc/self/statm").read_text(encoding="ascii").split()[1])
    return pages * resource.getpagesize() // 2**20, resource.getrusage(resource.RUSAGE_SELF).ru_maxrss // 1024


@contextmanager
def stored_minutes():
    """bench.load_minutes (the canonical series) on one connection for a market's pieces."""
    from bots.tradegenome_sentinel.store import db
    from bots.tradegenome_sentinel.strategies import bench
    conn = db.connect()
    try:
        yield lambda market, lo, hi: bench.load_minutes(market, lo, hi, conn)
    finally:
        conn.close()


def run_due(now_ms: int, done: dict, minutes_of=None, log=print) -> int:
    """Every market × timeframe whose candle has closed since its last run. Its minutes are read once, piece by piece."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    ch, n = indicators.settings("trendline")["chart"], 0
    for market in markets.keys():
        due = {tf: close for tf in tfs(market) if done.get((market, tf)) != (close := (now_ms - SETTLE_MS) // (ir_eval.TF_MIN[tf] * MIN))}
        if not due:
            continue
        t0, first = time.monotonic(), {tf: not usable(market, tf) for tf in due}
        spans = {}
        for tf, close in due.items():
            tf_min = ir_eval.TF_MIN[tf]
            days = look_back_days(tf_min, market) + (ch["keep_days"] if first[tf] else 0)
            spans[tf_min] = (now_ms - days * DAY_MS, close * tf_min * MIN)
        with nullcontext(minutes_of) if minutes_of else stored_minutes() as load:
            rows = candles_of(load, market, spans)
        for tf, close in due.items():
            refresh(market, tf, ir_eval.TF_MIN[tf], now_ms, rows.pop(ir_eval.TF_MIN[tf]), first[tf])
            done[(market, tf)] = close
            n += 1
        if any(first.values()) or time.monotonic() - t0 > 5:
            now_mb, peak = memory_mb()
            log(f"{market} {', '.join(due)}: {time.monotonic() - t0:.1f} s, memory {now_mb} MB, highest so far {peak} MB")
    return n


_READ: dict = {}


def file_of(p: Path) -> dict | None:
    """A stored file, kept until the job writes it again; None when there is none."""
    try:
        stamp = p.stat().st_mtime_ns
    except FileNotFoundError:
        return None
    hit = _READ.get(p)
    if hit is None or hit[0] != stamp:
        hit = _READ[p] = (stamp, json.loads(p.read_text(encoding="utf-8")))
    return hit[1]


def read(market: str, tf: str, frm: int, to: int) -> dict:
    """The stored lines that touch [frm, to] (ms): a file read. For the chart's request."""
    body = file_of(path_of(market, tf))
    if body is None:
        return {"error": "no trend lines stored for this market and timeframe yet"}
    return {**body, "lines": [x for x in body["lines"] if x["path"][0][0] <= to and (x["end_ms"] is None or x["end_ms"] >= frm)]}


def main() -> None:
    try:
        os.nice(10)
    except OSError:
        pass
    from bots.tradegenome_sentinel.marks import chart_levels
    done: dict = {}
    say = lambda m: print(f"{datetime.now(UTC):%H:%M:%S} {m}", flush=True)  # noqa: E731
    while True:
        try:
            run_due(int(time.time() * 1000), done, log=say)
            chart_levels.run_due(int(time.time() * 1000), done, log=say)
        except Exception as e:  # noqa: BLE001 - a missing minute or a database restart: the next round tries again
            print(f"run failed: {type(e).__name__}: {e}", file=sys.stderr, flush=True)
            time.sleep(30)
        time.sleep(EVERY_S)


if __name__ == "__main__":
    main()
