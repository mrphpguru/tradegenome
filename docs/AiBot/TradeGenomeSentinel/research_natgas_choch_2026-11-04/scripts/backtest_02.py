"""Natural gas NG-CH 0.2, first 15M CHoCH, 3M gap entry, trailing with 15M swings (doc 57). Read-only, no orders. struct-0.1, unchanged.

    python -I backtest_02.py --checks     the rule checks only
    python -I backtest_02.py              checks, then the build check: 1 Apr to 31 Jul 2026. Nothing from 1 Aug on is loaded.
"""
from __future__ import annotations

import json
import math
import sys
from collections import Counter
from datetime import UTC, date, datetime, timedelta
from decimal import Decimal
from pathlib import Path
from statistics import mean, median
from types import SimpleNamespace as NS

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import backtest as B  # noqa: E402
from backtest import M1, M3, M15, NY, SEAL, SPLIT, TICK, blackout, ms, net_r, tk  # noqa: E402

MIN_GAP, MIN_STOP = 5, 20
H4 = 4 * 3_600_000


def find_setup(d, events15, bars15, bars3, count, window=None):
    a, z = window or (ms(d, 7, 30), ms(d, 11, 30))
    ev = next((e for e in events15 if a < e.at_ms <= z), None)
    if ev is None:
        return None
    count["first CHoCH"] += 1
    s = 1 if ev.direction == "up" else -1
    keys = [k for k in sorted(bars15) if ev.ref_ms <= k <= ev.formed_ms]
    if not keys:
        return None
    origin = min(keys, key=lambda k: bars15[k][2]) if s == 1 else max(keys, key=lambda k: bars15[k][1])
    level = bars15[origin][2] if s == 1 else bars15[origin][1]
    last_open = ev.formed_ms + M15 - M3  # the newest 3M candle that closes by the CHoCH candle's close
    gap = None
    for k in sorted((k for k in bars3 if origin <= k <= last_open), reverse=True):
        mid_k, c = k + M3, k + 2 * M3
        if c > last_open or mid_k not in bars3 or c not in bars3:
            continue
        low, high = (bars3[k][1], bars3[c][2]) if s == 1 else (bars3[c][1], bars3[k][2])
        if tk(high - low) >= MIN_GAP:
            gap = (low, high, bars3[mid_k][2] if s == 1 else bars3[mid_k][1])
            break
    if gap is None:
        return None
    count["3M gap"] += 1
    mid = (gap[0] + gap[1]) / 2
    mid = round(math.floor(round(mid / TICK, 6)) * TICK, 3) if s == 1 else round(math.ceil(round(mid / TICK, 6)) * TICK, 3)
    cancel = None
    k = ev.formed_ms + M15
    while k + M15 <= z:
        if k in bars15 and ((s == 1 and bars15[k][3] < level) or (s == -1 and bars15[k][3] > level)):
            cancel = k + M15
            break
        k += M15
    return {"day": d, "s": s, "start": ev.at_ms, "deadline": z, "cancel": cancel, "mid": mid, "gap": gap[:2], "candle_b": gap[2], "origin": origin, "level": level, "choch_ms": ev.formed_ms, "ref_ms": ev.ref_ms}


def trade(su, minutes, at, lows, highs, free, count):
    """-> the trade (with open=True if it never exits), or None."""
    s, mid, d = su["s"], su["mid"], su["day"]
    i = at.get(su["start"])
    if i is None:
        return None
    through = round(mid - s * TICK, 3)
    fill = None
    while i < len(minutes) and minutes[i][0] + M1 <= su["deadline"]:
        m = minutes[i]
        if su["cancel"] is not None and m[0] >= su["cancel"]:
            count["cancelled"] += 1
            return None
        if not blackout(d, m[0]) and ((s == 1 and m[3] <= through) or (s == -1 and m[2] >= through)):
            fill = i
            break
        i += 1
    if fill is None:
        return None
    t0 = minutes[fill][0]
    if t0 < free:
        count["skipped, a trade was open"] += 1
        return None
    count["filled"] += 1
    raw = tk(abs(mid - (su["candle_b"] - s * TICK)))
    dist = max(raw, MIN_STOP) if s * (mid - (su["candle_b"] - s * TICK)) > 0 else MIN_STOP
    first = round(mid - s * dist * TICK, 3) if raw < MIN_STOP or s * (mid - (su["candle_b"] - s * TICK)) <= 0 else round(su["candle_b"] - s * TICK, 3)
    risk = abs(mid - first)
    stop = first
    moves = 0
    best = 0.0
    steps = [[t0, first]]
    m = minutes[fill]
    px = t = None
    if (s == 1 and m[3] <= stop) or (s == -1 and m[2] >= stop):
        px, t = stop, m[0]
    swing_list = lows if s == 1 else highs
    n = next((k for k, y in enumerate(swing_list) if y.at_ms > t0), len(swing_list))
    j = fill + 1
    while px is None and j < len(minutes):
        m = minutes[j]
        while n < len(swing_list) and swing_list[n].at_ms <= m[0]:
            new = round(swing_list[n].price - s * TICK, 3)
            if s * (new - stop) > 0:
                stop = new
                moves += 1
                steps.append([m[0], stop])
            n += 1
        if (s == 1 and m[1] <= stop) or (s == -1 and m[1] >= stop):
            px, t = m[1], m[0]
            break
        if (s == 1 and m[3] <= stop) or (s == -1 and m[2] >= stop):
            px, t = stop, m[0]
            break
        best = max(best, (m[2] - mid) if s == 1 else (mid - m[3]))
        j += 1
    row = {"day": d.isoformat(), "side": "buy" if s == 1 else "sell", "s": s, "entry": mid, "first_stop": first, "stop_ticks": tk(risk), "raw_stop_ticks": raw, "signal_ms": t0, "gap": su["gap"], "choch_ms": su["choch_ms"], "ref_ms": su["ref_ms"], "origin_ms": su["origin"],
           "trail_moves": moves, "best_ticks": tk(best), "steps": steps}
    if px is None:
        return {**row, "open": True, "last_ms": minutes[-1][0], "last_stop": stop}
    return {**row, "open": False, "exit": px, "exit_ms": t, "last_stop": stop, "r": net_r(s, mid, px, risk, 0, TICK), "r2": net_r(s, mid, px, risk, 0, 2 * TICK), "gross_r": s * (px - mid) / risk,
            "hold_min": (t - t0) / M1, "funding_marks": t // H4 - t0 // H4}


def score(rows):
    done = [y for y in rows if not y["open"]]
    if not done:
        return {"n": 0, "net_r": 0.0, "net_r_2ticks": 0.0, "still_open": len(rows)}
    rs = [y["r"] for y in done]
    e, l = [y["r"] for y in done if y["signal_ms"] < SPLIT], [y["r"] for y in done if y["signal_ms"] >= SPLIT]
    run = worst = 0
    for r in rs:
        run = run + 1 if r <= 0 else 0
        worst = max(worst, run)
    top = sorted(rs, reverse=True)
    wins, loss = [r for r in rs if r > 0], [r for r in rs if r <= 0]
    return {"n": len(rs), "still_open": len(rows) - len(done), "won": round(100 * mean(r > 0 for r in rs), 1), "net_r": round(sum(rs), 1), "avg_r": round(mean(rs), 3), "net_r_2ticks": round(sum(y["r2"] for y in done), 1), "gross_r": round(sum(y["gross_r"] for y in done), 1),
            "avg_win": round(mean(wins), 2) if wins else None, "avg_loss": round(mean(loss), 2) if loss else None, "best_3": [round(x, 2) for x in top[:3]], "net_without_best_3": round(sum(top[3:]), 1), "worst_run": worst,
            "apr_may": [round(sum(e), 1), len(e)], "jun_jul": [round(sum(l), 1), len(l)], "buy": [round(sum(y["r"] for y in done if y["s"] == 1), 1), sum(y["s"] == 1 for y in done)], "sell": [round(sum(y["r"] for y in done if y["s"] == -1), 1), sum(y["s"] == -1 for y in done)],
            "median_first_stop": median(y["stop_ticks"] for y in done), "at_minimum_stop": sum(y["raw_stop_ticks"] < MIN_STOP for y in done), "median_hold_min": median(y["hold_min"] for y in done), "longest_hold_hours": round(max(y["hold_min"] for y in done) / 60, 1),
            "held_past_17_ny": sum(y["hold_min"] > 300 for y in done), "median_funding_marks": median(y["funding_marks"] for y in done), "max_funding_marks": max(y["funding_marks"] for y in done), "exited_with_trail": sum(y["trail_moves"] > 0 for y in done)}


def checks():
    d = date(2026, 7, 1)
    t = lambda h, m: ms(d, h, m)
    b15 = {t(6, 30): (3.0, 3.01, 2.99, 3.0), t(6, 45): (3.0, 3.0, 2.90, 2.95), t(7, 0): (2.95, 3.0, 2.95, 3.0), t(7, 15): (3.0, 3.05, 3.0, 3.04), t(7, 30): (3.04, 3.06, 3.03, 3.05)}
    b3 = {t(6, 45): (3.0, 3.0, 2.90, 2.92), t(6, 48): (2.92, 2.94, 2.92, 2.94), t(6, 51): (2.94, 2.95, 2.93, 2.95),
          t(6, 54): (2.95, 2.96, 2.95, 2.96), t(6, 57): (2.96, 2.965, 2.955, 2.965), t(7, 0): (2.965, 2.97, 2.96, 2.97), t(7, 3): (2.97, 3.0, 2.97, 3.0), t(7, 6): (3.0, 3.03, 2.98, 3.03), t(7, 9): (3.03, 3.04, 3.0, 3.03)}
    for k in range(t(7, 12), t(7, 45), M3):
        b3[k] = (3.03, 3.04, 3.03, 3.03)
    ev = NS(direction="up", ref_ms=t(6, 30), formed_ms=t(7, 30), at_ms=t(7, 45))
    c = Counter()
    su = find_setup(d, [ev], b15, b3, c)
    assert su["level"] == 2.90 and su["origin"] == t(6, 45)
    assert su["gap"] == (2.97, 2.98) and su["mid"] == 2.975 and su["candle_b"] == 2.97, su  # a 07:00, b 07:03, c 07:06: the newest gap of 5+ ticks (a 07:03 to c 07:09 has none)
    assert find_setup(d, [NS(direction="up", ref_ms=t(6, 30), formed_ms=t(7, 30), at_ms=t(11, 45))], b15, b3, c) is None  # after the session
    base = {"day": d, "s": 1, "start": t(8, 0), "deadline": t(11, 30), "cancel": None, "mid": 3.0, "gap": (2.99, 3.01), "candle_b": 2.95, "origin": t(6, 45), "level": 2.9, "choch_ms": t(7, 45), "ref_ms": t(6, 30)}
    def mins(rows, start=None):
        return [((start or t(8, 0)) + k * M1, *r) for k, r in enumerate(rows)]
    def run(rows, su=base, lows=(), highs=(), free=0):
        mm = mins(rows, su["start"])
        return trade(su, mm, {m[0]: i for i, m in enumerate(mm)}, list(lows), list(highs), free, Counter())
    flat = (3.02, 3.03, 3.02, 3.02)
    assert run([(3.0, 3.0, 3.0, 3.0)] + [flat] * 3) is None  # reaches the midpoint, does not trade through
    x = run([(3.01, 3.01, 2.999, 3.01)] + [flat] * 3)
    assert x["open"] is True and x["entry"] == 3.0 and x["first_stop"] == 2.949 and x["stop_ticks"] == 51  # candle b minus a tick, wider than the minimum
    tight = {**base, "candle_b": 2.995}
    x = run([(3.01, 3.01, 2.999, 3.01)] + [flat], tight)
    assert x["first_stop"] == 2.98 and x["stop_ticks"] == 20 and x["raw_stop_ticks"] == 6  # the 20-tick minimum
    x = run([(3.01, 3.01, 2.94, 3.0)])
    assert x["open"] is False and x["exit"] == 2.949  # the fill candle can reach the stop
    x = run([(3.01, 3.01, 2.999, 3.01), (3.0, 3.0, 2.90, 2.95)])
    assert x["exit"] == 2.949
    assert abs(x["r"] - ((2.949 - TICK - 3.0) - (3.0 + 2.949 - TICK) * B.FEE) / .051) < 1e-9  # a stop pays a tick; the limit entry does not
    x = run([(3.01, 3.01, 2.999, 3.01), (2.90, 2.90, 2.88, 2.89)])
    assert x["exit"] == 2.90  # opens past the stop: its open
    t1 = t(8, 2)
    up = [(3.01, 3.01, 2.999, 3.01), flat, flat, (3.02, 3.05, 3.02, 3.04), (3.04, 3.04, 3.0, 3.0), (3.0, 3.0, 2.97, 2.98)]
    x = run(up, lows=[NS(at_ms=t1, price=3.0)])  # a swing low confirmed after the entry: stop to 2.999, reached later
    assert x["exit"] == 2.999 and x["trail_moves"] == 1 and x["gross_r"] < 0.01, x
    x = run(up, lows=[NS(at_ms=t(8, 0), price=3.0)])  # confirmed at or before the fill: not used
    assert x["trail_moves"] == 0 and x["open"] is True, x
    x = run(up, lows=[NS(at_ms=t1, price=3.0), NS(at_ms=t(8, 3), price=2.96)])  # a lower swing low never moves the stop back
    assert x["last_stop"] == 2.999 and x["trail_moves"] == 1
    x = run(up, lows=[NS(at_ms=t(8, 20), price=3.0)])  # a swing that is not yet confirmed changes nothing
    assert x["trail_moves"] == 0
    assert run([(3.01, 3.01, 2.999, 3.01)], {**base, "cancel": t(8, 0)}) is None  # cancelled
    assert run([(3.01, 3.01, 2.999, 3.01)] + [flat], free=t(8, 30)) is None  # another trade still open
    sell = {**base, "s": -1, "mid": 3.0, "candle_b": 3.05, "level": 3.1}
    x = run([(2.99, 3.001, 2.99, 2.99), (2.99, 2.99, 2.98, 2.98), (2.98, 2.98, 2.97, 2.97), (2.97, 2.975, 2.96, 2.97), (2.97, 3.0, 2.97, 3.0)], sell, highs=[NS(at_ms=t(8, 3), price=2.98)])
    assert x["side"] == "sell" and x["first_stop"] == 3.051 and x["exit"] == 2.981 and x["trail_moves"] == 1 and x["gross_r"] > 0, x  # mirrored; a profit by the trail
    th = date(2026, 7, 2)
    su_th = {**base, "day": th, "start": ms(th, 10, 15), "deadline": ms(th, 11, 30)}
    assert run([(3.01, 3.01, 2.999, 3.01)] * 30, su_th) is None  # Thursday 10:15 to 10:45: no fill
    print("checks passed")


def load(last_exclusive):
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.data.aggregate import aggregate
    from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
    from bots.tradegenome_sentinel.data.session_series import build
    from bots.tradegenome_sentinel.instrument import pipeline, profile
    from bots.tradegenome_sentinel.state.structure_events import CHOCH, classify
    from bots.tradegenome_sentinel.state.swings import HIGH, LOW, swings
    from bots.tradegenome_sentinel.store.db import connect

    conn = connect()
    c = conn.cursor()
    c.execute("SELECT open_ms, open, high, low, close, volume FROM sentinel_raw_candles WHERE pair='B-NATGAS_USDT' AND resolution='1' AND open_ms < %s ORDER BY open_ms", (int(last_exclusive.timestamp() * 1000),))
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
        e15 = [NS(direction=e.direction, ref_ms=stamp(e.ref_opened_at), formed_ms=stamp(e.formed_at), at_ms=stamp(e.confirmed_at)) for e in classify(s15) if e.label == CHOCH and e.status == "confirmed" and e.ref_opened_at is not None]
        sw = swings(s15)
    lows = [NS(at_ms=stamp(y.confirmed_at), price=float(y.price), opened_ms=stamp(y.opened_at)) for y in sw if y.kind == LOW]
    highs = [NS(at_ms=stamp(y.confirmed_at), price=float(y.price), opened_ms=stamp(y.opened_at)) for y in sw if y.kind == HIGH]
    def bars(series):
        return {stamp(e.opened_at): (float(e.bar.open), float(e.bar.high), float(e.bar.low), float(e.bar.close)) for e in series.entries if e.bar is not None and e.valid}
    minutes = [(stamp(k), float(filled[k].open), float(filled[k].high), float(filled[k].low), float(filled[k].close)) for k in keys]
    return minutes, e15, bars(s3), bars(s15), lows, highs


def main():
    checks()
    if "--checks" in sys.argv:
        return
    minutes, e15, b3, b15, lows, highs = load(SEAL)
    assert minutes[-1][0] < int(SEAL.timestamp() * 1000)
    at = {m[0]: i for i, m in enumerate(minutes)}
    first, last = (datetime.fromtimestamp(minutes[k][0] / 1000, UTC).astimezone(NY).date() for k in (0, -1))
    count, rows, d, free = Counter(), [], first, 0
    while d <= last:
        day, d = d, d + timedelta(days=1)
        if day.weekday() >= 5:
            continue
        count["weekdays"] += 1
        su = find_setup(day, e15, b15, b3, count)
        if not su:
            continue
        x = trade(su, minutes, at, lows, highs, free, count)
        if x:
            rows.append(x)
            free = x.get("exit_ms", 2 ** 62)
    s = score(rows)
    out = {"data": {"first": first.isoformat(), "last": last.isoformat(), "minutes": len(minutes)}, "funnel": dict(count), "result": s, "pass_numbers": bool(s["n"] >= 20 and s["net_r"] > 0 and s["net_r_2ticks"] > 0)}
    print(json.dumps(out, indent=1))
    for y in rows:
        ny = lambda z: datetime.fromtimestamp(z / 1000, UTC).astimezone(NY).strftime("%d %b %H:%M")
        if y["open"]:
            print(y["day"], y["side"], "entry", y["entry"], "STILL OPEN at the end of the data, stop", y["last_stop"])
        else:
            print(y["day"], y["side"], "entry", y["entry"], "at", ny(y["signal_ms"]), "stop", y["stop_ticks"], "ticks", "trail", y["trail_moves"], "exit", y["exit"], "at", ny(y["exit_ms"]), f"{y['r']:+.2f}R", "best", y["best_ticks"], "hold", round(y["hold_min"] / 60, 1), "h")
    res = HERE.parent / "results"
    res.mkdir(exist_ok=True)
    (res / "build_check_02.json").write_text(json.dumps({**out, "trades": rows}, indent=1, default=str), encoding="utf-8", newline="\n")


if __name__ == "__main__":
    main()
