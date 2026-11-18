"""Builds the natural gas day-by-day research page's data (results/days/*.json). Exploration, not a frozen test. Read-only, no orders.

The day is CoinDCX's: 05:30 IST to 05:30 IST (00:00 to 24:00 UTC). No session limit. Otherwise the rule is doc 57's: first 15M CHoCH of the day, 3M gap in
that move, limit at its midpoint, first stop below the gap's middle candle with a 20-tick minimum, trailing with confirmed 15M swings.
"""
from __future__ import annotations

import json
import sys
from bisect import bisect_left
from collections import Counter
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from pathlib import Path
from types import SimpleNamespace as NS

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import backtest_02 as C  # noqa: E402
from backtest import M1, M3, M15, TICK  # noqa: E402

DAY = 86_400_000
QTY = 100


def load():
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.data.aggregate import aggregate
    from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
    from bots.tradegenome_sentinel.data.session_series import build
    from bots.tradegenome_sentinel.instrument import pipeline, profile
    from bots.tradegenome_sentinel.state.structure_events import BOS, CHOCH, MSS, classify
    from bots.tradegenome_sentinel.state.swings import HIGH, LOW, swings
    from bots.tradegenome_sentinel.store.db import connect

    conn = connect()
    c = conn.cursor()
    c.execute("SELECT open_ms, open, high, low, close, volume FROM sentinel_raw_candles WHERE pair='B-NATGAS_USDT' AND resolution='1' ORDER BY open_ms")
    rows = c.fetchall()
    conn.close()
    m1 = {}
    for t, o, h, lo, x, v in rows:
        at = datetime.fromtimestamp(int(t) / 1000, UTC)
        m1[at] = Bar(Timeframe.M1, at, Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(x)), Decimal(str(v or 0)))
    filled, _ = pipeline.fill_no_trade(profile.get("natgas"), m1)
    keys = sorted(filled)
    start, end = keys[0], keys[-1] + timedelta(minutes=1)
    stamp = lambda z: int(z.timestamp() * 1000)
    with definition.active(definition.LQ05):
        ag = {tf: aggregate(filled, tf) for tf in (Timeframe.M3, Timeframe.M15)}
        s3, s15 = build(Timeframe.M3, filled, ag, end, start=start), build(Timeframe.M15, filled, ag, end, start=start)
        events = [e for e in classify(s15) if e.label in (BOS, CHOCH, MSS) and e.status == "confirmed" and e.ref_opened_at is not None]
        sw = swings(s15)
    marks = [{"t": stamp(e.formed_at), "at": stamp(e.confirmed_at), "label": e.label, "dir": e.direction, "price": float(e.ref_price), "ref": stamp(e.ref_opened_at)} for e in events]
    e15 = [NS(direction=m["dir"], ref_ms=m["ref"], formed_ms=m["t"], at_ms=m["at"]) for m in marks if m["label"] == CHOCH]
    lows = [NS(at_ms=stamp(y.confirmed_at), price=float(y.price)) for y in sw if y.kind == LOW]
    highs = [NS(at_ms=stamp(y.confirmed_at), price=float(y.price)) for y in sw if y.kind == HIGH]
    def bars(series):
        return {stamp(e.opened_at): (float(e.bar.open), float(e.bar.high), float(e.bar.low), float(e.bar.close)) for e in series.entries if e.bar is not None and e.valid}
    minutes = [(stamp(k), float(filled[k].open), float(filled[k].high), float(filled[k].low), float(filled[k].close)) for k in keys]
    return minutes, marks, e15, bars(s3), bars(s15), lows, highs


def usdt(row):
    """Net USDT at 100 quantity, with the same costs as R."""
    return round(row["r"] * row["stop_ticks"] * TICK * QTY, 2)


def main():
    minutes, marks, e15, b3, b15, lows, highs = load()
    at = {m[0]: i for i, m in enumerate(minutes)}
    times = [m[0] for m in minutes]
    k3, k15 = sorted(b3), sorted(b15)
    out = HERE.parent / "results" / "days"
    out.mkdir(parents=True, exist_ok=True)
    first = minutes[0][0] // DAY * DAY + DAY  # the first full day
    last = minutes[-1][0] // DAY * DAY
    free, open_from, cum, index = 0, None, 0.0, []
    day = first
    while day <= last:
        d = datetime.fromtimestamp(day / 1000, UTC).date()
        a, z = day, day + DAY
        has_bars = bisect_left(times, z) > bisect_left(times, a)
        count, status, reason, row = Counter(), "none", "", None
        su = None
        if not has_bars:
            reason = "Market closed."
        else:
            first_choch = next((e for e in e15 if a < e.at_ms <= z), None)
            su = C.find_setup(d, e15, b15, b3, count, window=(a, z))
            if first_choch is None:
                reason = "No 15M CHoCH this day."
            elif su is None:
                reason = "First 15M CHoCH had no 3M gap of 5 ticks in its move."
            else:
                before = Counter(count)
                j = bisect_left(times, su["start"])
                su = {**su, "start": times[j]} if j < len(times) else su
                row = C.trade(su, minutes, at, lows, highs, free, count)
                if row is None:
                    if count["cancelled"] > before["cancelled"]:
                        reason = "Cancelled: a 15M close beyond the start of the move before the fill."
                    elif count["skipped, a trade was open"] > before["skipped, a trade was open"]:
                        reason = "Setup came while an earlier trade was still open."
                    else:
                        reason = "Price did not come back to the midpoint by the day's end."
        if row:
            status = "open" if row["open"] else ("win" if row["r"] > 0 else "loss")
            if row["open"]:
                row["float_r"] = round((row["s"] * (minutes[-1][4] - row["entry"])) / (row["stop_ticks"] * TICK), 2)
                free = 2 ** 62
            else:
                free = row["exit_ms"]
                row["usdt"] = usdt(row)
                row["r"], row["r2"], row["gross_r"] = round(row["r"], 2), round(row["r2"], 2), round(row["gross_r"], 2)
                cum = round(cum + row["r"], 2)
            reason = "Trade taken."
        elif has_bars and free > a and free != 0 and index and any(x["status"] in ("win", "loss", "open") and x["exit_ms"] and x["exit_ms"] > a for x in index[-5:]):
            carried = next(x for x in reversed(index) if x["status"] in ("win", "loss", "open") and x["exit_ms"] and x["exit_ms"] > a)
            reason = f"{reason} A trade from {carried['day']} was still open at the day's start."
        end = max(z, row.get("exit_ms", row.get("last_ms", z)) + 2 * 3_600_000 if row else z)
        m15 = [[k // 1000, *b15[k]] for k in k15[bisect_left(k15, a - 2 * DAY):bisect_left(k15, end)]]
        m3 = [[k // 1000, *b3[k]] for k in k3[bisect_left(k3, a - 8 * 3_600_000):bisect_left(k3, end)]]
        ev = [m for m in marks if a - 2 * DAY <= m["t"] < end]
        (out / f"{d.isoformat()}.json").write_text(json.dumps({"day": d.isoformat(), "start": a // 1000, "end": z // 1000, "status": status, "reason": reason, "setup": None if not su else {"s": su["s"], "gap": su["gap"], "mid": su["mid"], "level": su["level"], "choch": su["choch_ms"] // 1000, "ref": su["ref_ms"] // 1000},
                                                                  "trade": row, "m15": m15, "m3": m3, "events": ev}, separators=(",", ":")), encoding="utf-8", newline="\n")
        index.append({"day": d.isoformat(), "weekday": d.strftime("%a"), "status": status, "reason": reason, "side": row["side"] if row else None, "r": row.get("r") if row else None, "float_r": row.get("float_r") if row else None, "usdt": row.get("usdt") if row else None, "cum": cum,
                      "exit_ms": row.get("exit_ms") if row else None, "trail": row["trail_moves"] if row else None, "stop_ticks": row["stop_ticks"] if row else None, "entry_ms": row["signal_ms"] if row else None, "best": row["best_ticks"] if row else None})
        day += DAY
    done = [x for x in index if x["status"] in ("win", "loss")]
    (out.parent / "days_index.json").write_text(json.dumps({"built_utc": datetime.now(UTC).isoformat(), "data_to": minutes[-1][0] // 1000, "qty": QTY, "days": index}, separators=(",", ":")), encoding="utf-8", newline="\n")
    print("days", len(index), "with trades", len(done), "still open", sum(x["status"] == "open" for x in index), "won", sum(x["status"] == "win" for x in done), "net R", round(sum(x["r"] for x in done), 1))
    months = {}
    for x in done:
        months.setdefault(x["day"][:7], []).append(x["r"])
    print({k: (len(v), round(sum(v), 1), round(100 * sum(r > 0 for r in v) / len(v))) for k, v in sorted(months.items())})
    print("reasons", Counter(x["reason"].split(" A trade")[0] for x in index))
    for x in index[-6:]:
        print(x["day"], x["weekday"], x["status"], x["side"], "r", x["r"], "usdt", x["usdt"], "|", x["reason"])


if __name__ == "__main__":
    main()
