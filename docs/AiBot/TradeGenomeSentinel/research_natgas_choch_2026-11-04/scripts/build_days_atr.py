"""Natural gas day-by-day data, owner rule of 4 Nov: fixed 1:2, no trail, stop at the FVG candle plus an ATR buffer. Exploration on seen data, not a frozen test. Read-only, no orders.

Setup as build_days.py: first 15M CHoCH of the CoinDCX day, newest 3M gap of 5 ticks in the move, limit at its middle, one trade at a time.
Stop: the gap's middle candle extreme plus 0.5 x Wilder ATR(14) on 3M, through the last 3M candle closed by the CHoCH close, rounded up to a whole tick, at least 1 tick.
The 0.5 was fixed before any result was seen. 0.25 and 1.0 run only as a check on how much the result depends on it.
"""
from __future__ import annotations

import json
import math
import sys
from bisect import bisect_left
from collections import Counter
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import backtest_02 as C  # noqa: E402
import build_days as B  # noqa: E402
from backtest import M3, TICK, net_r  # noqa: E402
from explore_stop_target import fill_at  # noqa: E402

DAY, QTY, TARGET, ATR_N, MULTIPLE = B.DAY, B.QTY, 2, 14, 0.5


def wilder_atr(b3: dict) -> dict:
    """Open ms of a 3M candle -> Wilder ATR(14) through that candle. A missing candle restarts it, as facts/rejection_quality.py does for an invalid entry."""
    out, prev_key, prev_close, atr, seed = {}, None, None, None, []
    for k in sorted(b3):
        _, h, lo, c = b3[k]
        if prev_key is None or k != prev_key + M3:
            atr, seed, prev_close = None, [], None
        tr = h - lo if prev_close is None else max(h - lo, abs(h - prev_close), abs(lo - prev_close))
        if atr is None:
            seed.append(tr)
            if len(seed) == ATR_N:
                atr = sum(seed) / ATR_N
        else:
            atr = (atr * (ATR_N - 1) + tr) / ATR_N
        if atr is not None:
            out[k] = atr
        prev_key, prev_close = k, c
    return out


def buffer_ticks(atr: float, multiple: float) -> int:
    return max(1, math.ceil(round(atr * multiple / TICK, 6)))


def simulate(su, fill, minutes, atr_value, multiple):
    s, mid = su["s"], su["mid"]
    buf = buffer_ticks(atr_value, multiple)
    stop = round(su["candle_b"] - s * buf * TICK, 3)
    risk = abs(mid - stop)
    target = round(mid + s * TARGET * risk, 3)
    t0 = minutes[fill][0]
    row = {"day": su["day"].isoformat(), "side": "buy" if s == 1 else "sell", "s": s, "entry": mid, "first_stop": stop, "target": target, "stop_ticks": round(risk / TICK), "buffer_ticks": buf, "atr_ticks": round(atr_value / TICK, 1), "candle_b": su["candle_b"],
           "signal_ms": t0, "gap": su["gap"], "choch_ms": su["choch_ms"], "ref_ms": su["ref_ms"], "origin_ms": su["origin"], "trail_moves": 0, "steps": [[t0, stop]]}
    best, px, kind, t = 0.0, None, None, None
    m = minutes[fill]
    if (s == 1 and m[3] <= stop) or (s == -1 and m[2] >= stop):
        px, kind, t = stop, "stop", m[0]
    j = fill + 1
    while px is None and j < len(minutes):
        m = minutes[j]
        if (s == 1 and m[1] <= stop) or (s == -1 and m[1] >= stop):
            px, kind, t = m[1], "stop", m[0]
        elif (s == 1 and m[3] <= stop) or (s == -1 and m[2] >= stop):
            px, kind, t = stop, "stop", m[0]
        elif (s == 1 and m[2] >= target) or (s == -1 and m[3] <= target):
            px, kind, t = target, "target", m[0]
        else:
            best = max(best, (m[2] - mid) if s == 1 else (mid - m[3]))
        j += 1
    row["best_ticks"] = round((risk * TARGET if kind == "target" else best) / TICK)
    if px is None:
        return {**row, "open": True, "last_ms": minutes[-1][0], "last_stop": stop}
    slip = 0 if kind == "target" else TICK
    r = net_r(s, mid, px, risk, 0, slip)
    return {**row, "open": False, "exit": px, "exit_kind": kind, "exit_ms": t, "last_stop": stop, "r": round(r, 2), "r2": round(net_r(s, mid, px, risk, 0, slip + (TICK if kind == "stop" else 0)), 2), "gross_r": round(s * (px - mid) / risk, 2),
            "hold_min": round((t - t0) / 60000, 1), "quick": kind == "stop" and t - t0 <= 300_000, "usdt": round(r * risk * QTY, 2)}


def walk(data, multiple, on_day=None):
    minutes, e15, b3, b15, at, times, atr = data
    day, last, free, rows, open_trades = minutes[0][0] // DAY * DAY + DAY, minutes[-1][0] // DAY * DAY, 0, [], 0
    while day <= last:
        a, z = day, day + DAY
        d = datetime.fromtimestamp(day / 1000, UTC).date()
        has_bars = bisect_left(times, z) > bisect_left(times, a)
        count, su, row, reason = Counter(), None, None, "Market closed."
        if has_bars:
            first = next((e for e in e15 if a < e.at_ms <= z), None)
            su = C.find_setup(d, e15, b15, b3, count, window=(a, z))
            if first is None:
                reason = "No 15M CHoCH this day."
            elif su is None:
                reason = "First 15M CHoCH had no 3M gap of 5 ticks in its move."
            else:
                j = bisect_left(times, su["start"])
                su = {**su, "start": times[j]} if j < len(times) else su
                last_3m = su["choch_ms"] + 900_000 - M3
                value = atr.get(last_3m)
                fill = fill_at(su, minutes, at)
                if fill is None:
                    reason = "Cancelled or price did not come back to the middle by the end of the day."
                elif minutes[fill][0] < free:
                    reason = "Setup came while an earlier trade was still open."
                elif value is None:
                    reason = "No ATR yet: fewer than 14 unbroken 3M candles before the CHoCH."
                else:
                    row = simulate(su, fill, minutes, value, multiple)
                    reason = "Trade taken."
                    if row["open"]:
                        free, open_trades = 2 ** 62, open_trades + 1
                    else:
                        free = row["exit_ms"]
                        rows.append(row)
        if on_day:
            on_day(d, a, z, su, row, reason)
        day += DAY
    return rows, open_trades


def summary(rows, left):
    n = len(rows)
    half = n // 2
    wins = [x for x in rows if x["r"] > 0]
    avg_stop = sum(x["stop_ticks"] for x in rows) / n
    return {"trades": n, "won": len(wins), "won_pct": round(100 * len(wins) / n, 1), "net_r": round(sum(x["r"] for x in rows), 1), "before_costs_r": round(sum(x["gross_r"] for x in rows), 1), "first_half_r": round(sum(x["r"] for x in rows[:half]), 1), "second_half_r": round(sum(x["r"] for x in rows[half:]), 1),
            "avg_win_r": round(sum(x["r"] for x in wins) / max(1, len(wins)), 2), "avg_loss_r": round(sum(x["r"] for x in rows if x["r"] <= 0) / max(1, n - len(wins)), 2), "breakeven_win_pct": round(100 * -sum(x["r"] for x in rows if x["r"] <= 0) / max(1, n - len(wins)) / (-sum(x["r"] for x in rows if x["r"] <= 0) / max(1, n - len(wins)) + sum(x["r"] for x in wins) / max(1, len(wins))), 1),
            "median_stop_ticks": sorted(x["stop_ticks"] for x in rows)[n // 2], "avg_stop_ticks": round(avg_stop, 1), "median_buffer_ticks": sorted(x["buffer_ticks"] for x in rows)[n // 2], "median_atr_ticks": sorted(x["atr_ticks"] for x in rows)[n // 2], "stopped_within_5_min": sum(x["quick"] for x in rows), "if_stops_slip_2_ticks_r": round(sum(x["r2"] for x in rows), 1), "usdt_at_100_qty": round(sum(x["usdt"] for x in rows), 1), "left_open": left}


def main():
    minutes, marks, e15, b3, b15, _, _ = B.load()
    at = {m[0]: i for i, m in enumerate(minutes)}
    times = [m[0] for m in minutes]
    atr = wilder_atr(b3)
    data = (minutes, e15, b3, b15, at, times, atr)
    k3, k15 = sorted(b3), sorted(b15)
    out = HERE.parent / "results" / "days_atr"
    out.mkdir(parents=True, exist_ok=True)
    index, cum = [], [0.0]

    def on_day(d, a, z, su, row, reason):
        status = "none"
        if row:
            status = "open" if row["open"] else ("win" if row["r"] > 0 else "loss")
            if not row["open"]:
                cum[0] = round(cum[0] + row["r"], 2)
            else:
                row["float_r"] = round(row["s"] * (minutes[-1][4] - row["entry"]) / (row["stop_ticks"] * TICK), 2)
        end = max(z, (row.get("exit_ms", row.get("last_ms", z)) + 2 * 3_600_000) if row else z)
        m15 = [[k // 1000, *b15[k]] for k in k15[bisect_left(k15, a - 2 * DAY):bisect_left(k15, end)]]
        m3 = [[k // 1000, *b3[k]] for k in k3[bisect_left(k3, a - 8 * 3_600_000):bisect_left(k3, end)]]
        ev = [m for m in marks if a - 2 * DAY <= m["t"] < end]
        setup = None if not su else {"s": su["s"], "gap": su["gap"], "mid": su["mid"], "level": su["level"], "choch": su["choch_ms"] // 1000, "ref": su["ref_ms"] // 1000}
        (out / f"{d.isoformat()}.json").write_text(json.dumps({"day": d.isoformat(), "start": a // 1000, "end": z // 1000, "status": status, "reason": reason, "setup": setup, "trade": row, "m15": m15, "m3": m3, "events": ev}, separators=(",", ":")), encoding="utf-8", newline="\n")
        index.append({"day": d.isoformat(), "weekday": d.strftime("%a"), "status": status, "reason": reason, "side": row["side"] if row else None, "r": row.get("r") if row else None, "float_r": row.get("float_r") if row else None, "usdt": row.get("usdt") if row else None, "cum": cum[0], "exit_ms": row.get("exit_ms") if row else None, "stop_ticks": row["stop_ticks"] if row else None, "entry_ms": row["signal_ms"] if row else None, "best": row["best_ticks"] if row else None})

    rows, left = walk(data, MULTIPLE, on_day)
    result = {"built_utc": datetime.now(UTC).isoformat(), "data_to_ms": minutes[-1][0], "note": "Exploration on seen data. Not a test.", "chosen_multiple": MULTIPLE, "chosen": summary(rows, left), "check_only": {}}
    print("0.5 ATR (chosen)", result["chosen"])
    for m in (0.25, 1.0):
        r, l = walk(data, m)
        result["check_only"][str(m)] = summary(r, l)
        print(m, "ATR (check only)", result["check_only"][str(m)])
    months = {}
    for x in rows:
        months.setdefault(x["day"][:7], []).append(x["r"])
    result["months"] = {k: {"trades": len(v), "net_r": round(sum(v), 1), "won": sum(r > 0 for r in v)} for k, v in sorted(months.items())}
    print(result["months"])
    print("reasons", Counter(x["reason"] for x in index))
    for x in rows:
        if x["day"] in ("2026-06-11", "2026-10-15", "2026-11-02"):
            print({k: x[k] for k in ("day", "side", "entry", "candle_b", "atr_ticks", "buffer_ticks", "first_stop", "stop_ticks", "target", "exit", "exit_kind", "r", "gross_r", "hold_min")})
    (out.parent / "days_atr_index.json").write_text(json.dumps({"built_utc": result["built_utc"], "data_to": minutes[-1][0] // 1000, "qty": QTY, "days": index}, separators=(",", ":")), encoding="utf-8", newline="\n")
    (out.parent / "explore_atr_stop.json").write_text(json.dumps(result, indent=1), encoding="utf-8", newline="\n")


if __name__ == "__main__":
    main()
