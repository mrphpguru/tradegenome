"""Natural gas, owner idea of 4 Nov: stop at the FVG candle plus a buffer, target 2R. Exploration on seen data, not a frozen test. Read-only, no orders.

Setup as build_days.py: first 15M CHoCH of the CoinDCX day, newest 3M gap of 5 ticks in the move, limit at its middle, one trade at a time.
Exits: A stop or 2R, nothing else (what FCR does). B the same, plus the stop trails confirmed 15M swings from entry.
C half closes at 2R, the rest moves its stop to entry and trails 15M swings with no target.
"""
from __future__ import annotations

import json
import sys
from bisect import bisect_left
from collections import Counter
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import backtest_02 as C  # noqa: E402
import build_days as B  # noqa: E402
from backtest import FEE, TICK, blackout, net_r  # noqa: E402

DAY = B.DAY
TARGET = 2


def fill_at(su, minutes, at):
    s, mid, d = su["s"], su["mid"], su["day"]
    i = at.get(su["start"])
    if i is None:
        return None
    through = round(mid - s * TICK, 3)
    while i < len(minutes) and minutes[i][0] + 60_000 <= su["deadline"]:
        m = minutes[i]
        if su["cancel"] is not None and m[0] >= su["cancel"]:
            return None
        if not blackout(d, m[0]) and ((s == 1 and m[3] <= through) or (s == -1 and m[2] >= through)):
            return i
        i += 1
    return None


def run(su, fill, minutes, lows, highs, buffer_ticks, mode):
    s, mid = su["s"], su["mid"]
    stop = round(su["candle_b"] - s * buffer_ticks * TICK, 3)
    risk = abs(mid - stop)
    target = round(mid + s * TARGET * risk, 3)
    t0 = minutes[fill][0]
    row = {"day": su["day"].isoformat(), "s": s, "entry": mid, "first_stop": stop, "stop_ticks": round(risk / TICK), "entry_ms": t0}
    m = minutes[fill]
    if (s == 1 and m[3] <= stop) or (s == -1 and m[2] >= stop):
        return {**row, "exit_ms": t0, "r": net_r(s, mid, stop, risk, 0, TICK), "gross": s * (stop - mid) / risk, "reached_target": False, "quick": True}
    swing_list = lows if s == 1 else highs
    n = next((k for k, y in enumerate(swing_list) if y.at_ms > t0), len(swing_list))
    banked = None
    j = fill + 1
    while j < len(minutes):
        m = minutes[j]
        if mode == "B" or banked is not None:
            while n < len(swing_list) and swing_list[n].at_ms <= m[0]:
                new = round(swing_list[n].price - s * TICK, 3)
                if s * (new - stop) > 0:
                    stop = new
                n += 1
        elif n < len(swing_list):
            while n < len(swing_list) and swing_list[n].at_ms <= m[0]:
                n += 1
        px = None
        if (s == 1 and m[1] <= stop) or (s == -1 and m[1] >= stop):
            px = m[1]
        elif (s == 1 and m[3] <= stop) or (s == -1 and m[2] >= stop):
            px = stop
        if px is not None:
            r, g = net_r(s, mid, px, risk, 0, TICK), s * (px - mid) / risk
            if banked is not None:
                r, g = 0.5 * banked[0] + 0.5 * r, 0.5 * banked[1] + 0.5 * g
            return {**row, "exit_ms": m[0], "r": r, "gross": g, "reached_target": banked is not None, "quick": m[0] - t0 <= 300_000}
        if banked is None and ((s == 1 and m[2] >= target) or (s == -1 and m[3] <= target)):
            r, g = net_r(s, mid, target, risk, 0, 0), float(TARGET)
            if mode in ("A", "B"):
                return {**row, "exit_ms": m[0], "r": r, "gross": g, "reached_target": True, "quick": False}
            banked = (r, g)
            stop = mid
        j += 1
    return {**row, "open": True}


def backtest(data, buffer_ticks, mode):
    minutes, e15, b3, b15, lows, highs, at, times = data
    day, last, free, out, left_open = minutes[0][0] // DAY * DAY + DAY, minutes[-1][0] // DAY * DAY, 0, [], 0
    while day <= last:
        d = datetime.fromtimestamp(day / 1000, UTC).date()
        count = Counter()
        su = C.find_setup(d, e15, b15, b3, count, window=(day, day + DAY))
        if su is not None:
            j = bisect_left(times, su["start"])
            if j < len(times):
                su = {**su, "start": times[j]}
            fill = fill_at(su, minutes, at)
            if fill is not None and minutes[fill][0] >= free:
                row = run(su, fill, minutes, lows, highs, buffer_ticks, mode)
                if row.get("open"):
                    left_open += 1
                    free = 2 ** 62
                else:
                    free = row["exit_ms"]
                    out.append(row)
        day += DAY
    return out, left_open


def summary(rows, left_open):
    if not rows:
        return {"trades": 0}
    n = len(rows)
    half = n // 2
    return {"trades": n, "won_pct": round(100 * sum(x["r"] > 0 for x in rows) / n, 1), "net_r": round(sum(x["r"] for x in rows), 1), "before_costs_r": round(sum(x["gross"] for x in rows), 1),
            "first_half_r": round(sum(x["r"] for x in rows[:half]), 1), "second_half_r": round(sum(x["r"] for x in rows[half:]), 1),
            "median_stop_ticks": sorted(x["stop_ticks"] for x in rows)[n // 2], "reached_2r": sum(x["reached_target"] for x in rows), "stopped_within_5_min": sum(x["quick"] for x in rows), "usdt_100_qty": round(sum(x["r"] * x["stop_ticks"] * TICK * 100 for x in rows), 1), "left_open": left_open}


def main():
    minutes, _, e15, b3, b15, lows, highs = B.load()
    at = {m[0]: i for i, m in enumerate(minutes)}
    data = (minutes, e15, b3, b15, lows, highs, at, [m[0] for m in minutes])
    result = {"built_utc": datetime.now(UTC).isoformat(), "data_to_ms": minutes[-1][0], "fee_each_side": FEE, "note": "Exploration on seen data. Not a test.", "runs": {}}
    for mode in "ABC":
        for buf in (1, 3, 5):
            rows, left = backtest(data, buf, mode)
            s = summary(rows, left)
            result["runs"][f"{mode}, buffer {buf}"] = s
            print(mode, "buffer", buf, s)
    rows, _ = backtest(data, 1, "A")
    sizes = {}
    for x in rows:
        k = "under 10" if x["stop_ticks"] < 10 else "10 to 19" if x["stop_ticks"] < 20 else "20 or more"
        sizes.setdefault(k, []).append(x["r"])
    result["A1_by_stop_size"] = {k: {"trades": len(v), "won_pct": round(100 * sum(r > 0 for r in v) / len(v), 1), "net_r": round(sum(v), 1)} for k, v in sizes.items()}
    print(result["A1_by_stop_size"])
    for x in rows[-6:]:
        print(x["day"], "buy" if x["s"] == 1 else "sell", "stop ticks", x["stop_ticks"], "r", round(x["r"], 2))
    for day in ("2026-06-11", "2026-11-02"):
        print(day, [(m, b, next((round(x["r"], 2) for x in backtest(data, b, m)[0] if x["day"] == day), None)) for m in "ABC" for b in (1,)])
    spreads = []
    for f in sorted(Path(r"D:\laragon\www\tradegenome\storage\bot-sentinel\instruments\natgas\spread").glob("*.jsonl")):
        for line in f.read_text(encoding="utf-8").splitlines():
            try:
                y = json.loads(line)
                spreads.append(round((y["ask"] - y["bid"]) / TICK))
            except (ValueError, KeyError, TypeError):
                pass
    if spreads:
        spreads.sort()
        result["spread_ticks"] = {"samples": len(spreads), "median": spreads[len(spreads) // 2], "p90": spreads[int(len(spreads) * 0.9)]}
        print(result["spread_ticks"])
    (HERE.parent / "results" / "explore_stop_target.json").write_text(json.dumps(result, indent=1), encoding="utf-8", newline="\n")


if __name__ == "__main__":
    main()
