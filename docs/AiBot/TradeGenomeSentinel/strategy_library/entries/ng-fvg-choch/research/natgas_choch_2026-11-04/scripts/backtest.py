"""Natural gas NG-CH 0.1, first CHoCH, versions A and B (doc 56). Read-only, no orders. Structure is struct-0.1, unchanged.

    python -I backtest.py --checks     the rule checks only
    python -I backtest.py              checks, then the build check: 1 Apr to 31 Jul 2026. Nothing from 1 Aug on is loaded.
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
from zoneinfo import ZoneInfo

HERE = Path(__file__).resolve().parent
REPO = next(p for p in HERE.parents if (p / "bots" / "tradegenome_sentinel").is_dir())
sys.path.insert(0, str(REPO))
sys.stdout.reconfigure(encoding="utf-8")

NY = ZoneInfo("America/New_York")
TICK, FEE = 0.001, 0.000118
M1, M3, M15 = 60_000, 180_000, 900_000
MIN_GAP, MIN_STOP, TARGET_R = 5, 20, 3
SEAL = datetime(2026, 8, 1, tzinfo=UTC)
SPLIT = int(datetime(2026, 6, 1, tzinfo=UTC).timestamp() * 1000)


def ms(d: date, h: int, m: int) -> int:
    return int(datetime(d.year, d.month, d.day, h, m, tzinfo=NY).timestamp() * 1000)


def tk(x: float) -> int:
    return round(x / TICK)


def net_r(s, entry, px, risk, entry_slip, exit_slip):
    e, x = entry + s * entry_slip, px - s * exit_slip
    return (s * (x - e) - (e + x) * FEE) / risk


def blackout(d: date, t: int) -> bool:
    return d.weekday() == 3 and ms(d, 10, 15) <= t < ms(d, 10, 45)


def find_setup(d: date, events15, bars15: dict, count: Counter):
    """Steps 1 to 6. bars15: open ms -> (o, h, l, c). events15: confirmed CHoCH events with .direction, .ref_ms, .formed_ms, .at_ms."""
    a, z = ms(d, 7, 30), ms(d, 11, 30)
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
    gap = None
    for k in sorted((k for k in keys if k >= origin), reverse=True):  # k = candle a, newest first
        b_, c_ = k + M15, k + 2 * M15
        if c_ > ev.formed_ms or b_ not in bars15 or c_ not in bars15:
            continue
        low, high = (bars15[k][1], bars15[c_][2]) if s == 1 else (bars15[c_][1], bars15[k][2])
        if tk(high - low) >= MIN_GAP:
            gap = (low, high)
            break
    if gap is None:
        return None
    count["gap"] += 1
    mid = (gap[0] + gap[1]) / 2
    mid = round(math.floor(round(mid / TICK, 6)) * TICK, 3) if s == 1 else round(math.ceil(round(mid / TICK, 6)) * TICK, 3)
    cancel = None
    k = ev.formed_ms + M15
    while k + M15 <= z:
        if k in bars15 and ((s == 1 and bars15[k][3] < level) or (s == -1 and bars15[k][3] > level)):
            cancel = k + M15
            break
        k += M15
    return {"day": d, "s": s, "start": ev.at_ms, "deadline": z, "cancel": cancel, "gap": gap, "mid": mid, "origin_level": level, "choch_ms": ev.formed_ms, "ref_ms": ev.ref_ms}


def walk(minutes, i, s, stop, target, end, fill_candle=None):
    """(price, ms, kind) from minute index i. fill_candle: A's fill candle, where only the stop can be reached."""
    if fill_candle is not None and ((s == 1 and fill_candle[3] <= stop) or (s == -1 and fill_candle[2] >= stop)):
        return stop, fill_candle[0], "stop"
    px, t = None, None
    while i < len(minutes) and minutes[i][0] <= end:
        m = minutes[i]
        if (s == 1 and m[1] <= stop) or (s == -1 and m[1] >= stop):
            return m[1], m[0], "stop"
        if (s == 1 and m[3] <= stop) or (s == -1 and m[2] >= stop):
            return stop, m[0], "stop"
        if (s == 1 and m[2] >= target) or (s == -1 and m[3] <= target):
            return target, m[0], "target"
        px, t = m[4], m[0]
        i += 1
    return (px, t, "time") if px is not None else None


def finish(su, version, entry, stop_raw, signal_ms, walk_from, minutes, fill_candle, entry_ticks):
    s = su["s"]
    dist = max(tk(abs(entry - stop_raw)), MIN_STOP)
    stop, risk = round(entry - s * dist * TICK, 3), dist * TICK
    target = round(entry + s * TARGET_R * risk, 3)
    done = walk(minutes, walk_from, s, stop, target, ms(su["day"], 14, 29), fill_candle)
    if done is None:
        return None
    px, t, kind = done
    ex = 0 if kind == "target" else 1
    return {"version": version, "day": su["day"].isoformat(), "side": "buy" if s == 1 else "sell", "s": s, "entry": entry, "stop": stop, "target": target, "stop_ticks": dist, "raw_stop_ticks": tk(abs(entry - stop_raw)),
            "exit": px, "kind": kind, "signal_ms": signal_ms, "exit_ms": t, "gap": su["gap"], "mid": su["mid"], "choch_ms": su["choch_ms"], "ref_ms": su["ref_ms"],
            "r": net_r(s, entry, px, risk, entry_ticks * TICK, ex * TICK), "r2": net_r(s, entry, px, risk, 2 * entry_ticks * TICK, 2 * ex * TICK)}


def version_a(su, minutes, at, count):
    s, mid, d = su["s"], su["mid"], su["day"]
    i = at.get(su["start"])
    if i is None:
        return None
    through = round(mid - s * TICK, 3)
    while i < len(minutes) and minutes[i][0] + M1 <= su["deadline"]:
        m = minutes[i]
        if su["cancel"] is not None and m[0] >= su["cancel"]:
            return None
        if not blackout(d, m[0]) and ((s == 1 and m[3] <= through) or (s == -1 and m[2] >= through)):
            far = su["gap"][0] if s == 1 else su["gap"][1]
            count["A filled"] += 1
            return finish(su, "A", mid, round(far - s * TICK, 3), m[0], i + 1, minutes, m, 0)
        i += 1
    return None


def version_b(su, minutes, at, events3, bars3, count):
    s, mid, d = su["s"], su["mid"], su["day"]
    i = at.get(su["start"])
    if i is None:
        return None
    touch = None
    while i < len(minutes) and minutes[i][0] + M1 <= su["deadline"]:
        m = minutes[i]
        if su["cancel"] is not None and m[0] >= su["cancel"]:
            return None
        if (s == 1 and m[3] <= mid) or (s == -1 and m[2] >= mid):
            touch = m[0]
            break
        i += 1
    if touch is None:
        return None
    count["B touched"] += 1
    want = "up" if s == 1 else "down"
    ev = next((e for e in events3 if e.direction == want and e.at_ms > touch and e.at_ms <= su["deadline"]), None)
    if ev is None:
        return None
    if su["cancel"] is not None and ev.at_ms > su["cancel"]:
        return None
    if blackout(d, ev.at_ms):
        return None
    first = touch // M3 * M3
    span = [bars3[k] for k in sorted(bars3) if first <= k <= ev.formed_ms]
    if not span or ev.formed_ms not in bars3:
        return None
    entry = bars3[ev.formed_ms][3]
    edge = min(b[2] for b in span) if s == 1 else max(b[1] for b in span)
    j = at.get(ev.at_ms)
    if j is None:
        return None
    count["B entered"] += 1
    return finish(su, "B", entry, round(edge - s * TICK, 3), ev.at_ms - M1, j, minutes, None, 1)


def score(rows):
    if not rows:
        return {"n": 0, "net_r": 0.0, "net_r_2ticks": 0.0}
    rs = [y["r"] for y in rows]
    e, l = [y["r"] for y in rows if y["signal_ms"] < SPLIT], [y["r"] for y in rows if y["signal_ms"] >= SPLIT]
    run = worst = 0
    for r in rs:
        run = run + 1 if r <= 0 else 0
        worst = max(worst, run)
    kinds = Counter(y["kind"] for y in rows)
    return {"n": len(rs), "won": round(100 * mean(r > 0 for r in rs), 1), "net_r": round(sum(rs), 1), "avg_r": round(mean(rs), 3), "net_r_2ticks": round(sum(y["r2"] for y in rows), 1),
            "apr_may": [round(sum(e), 1), len(e)], "jun_jul": [round(sum(l), 1), len(l)], "buy": [round(sum(y["r"] for y in rows if y["s"] == 1), 1), sum(y["s"] == 1 for y in rows)],
            "sell": [round(sum(y["r"] for y in rows if y["s"] == -1), 1), sum(y["s"] == -1 for y in rows)], "kinds": dict(kinds), "worst_run": worst,
            "median_stop_ticks": median(y["stop_ticks"] for y in rows), "at_minimum_stop": sum(y["raw_stop_ticks"] < MIN_STOP for y in rows)}


def checks():
    d = date(2026, 7, 1)  # a Wednesday, US summer: 07:30 New York = 11:30 UTC
    t = lambda h, m: ms(d, h, m)
    b = {}
    base = t(6, 0)
    for k in range(40):
        b[base + k * M15] = (3.0, 3.01, 2.99, 3.0)
    # a buy: origin low 2.90 at 07:00, gap between 07:15 (high 2.95) and 07:45 (low 2.97), CHoCH candle 08:00
    b[t(7, 0)] = (2.95, 2.96, 2.90, 2.94)
    b[t(7, 15)] = (2.94, 2.95, 2.93, 2.95)
    b[t(7, 30)] = (2.95, 3.0, 2.95, 2.99)
    b[t(7, 45)] = (2.99, 3.02, 2.97, 3.01)
    b[t(8, 0)] = (3.01, 3.05, 3.0, 3.04)
    ev = NS(direction="up", ref_ms=t(6, 30), formed_ms=t(8, 0), at_ms=t(8, 15))
    c = Counter()
    su = find_setup(d, [ev], b, c)
    assert su and su["s"] == 1 and su["origin_level"] == 2.90 and su["gap"] == (2.95, 2.97) and su["mid"] == 2.96, su
    b2 = dict(b)
    b2[t(7, 30)] = (2.95, 2.96, 2.95, 2.96)
    b2[t(8, 0)] = (3.01, 3.05, 2.965, 3.04)
    su = find_setup(d, [ev], b2, c)
    assert su["gap"] == (2.96, 2.965) and su["mid"] == 2.962, su  # the newest gap wins; the midpoint rounds down for a buy
    b3 = {k: v for k, v in b.items()}
    b3[t(7, 30)] = (2.95, 3.0, 2.95, 2.96)
    b3[t(7, 45)] = (2.96, 3.0, 2.95, 2.99)
    b3[t(8, 0)] = (2.99, 3.0, 2.95, 3.0)
    assert find_setup(d, [ev], b3, c) is None  # no gap of 5 ticks: no trade
    b4 = {k: (3.0, 3.01, 2.99, 3.0) for k in b}  # the mirror: origin high 3.10, gap 3.03 to 3.05, CHoCH candle 08:00, sell
    b4[t(7, 0)] = (3.05, 3.10, 3.04, 3.06)
    b4[t(7, 15)] = (3.06, 3.07, 3.05, 3.05)
    b4[t(7, 30)] = (3.05, 3.05, 3.0, 3.01)
    b4[t(7, 45)] = (3.01, 3.03, 2.98, 2.99)
    b4[t(8, 0)] = (2.99, 3.0, 2.95, 2.96)
    su = find_setup(d, [NS(direction="down", ref_ms=t(6, 30), formed_ms=t(8, 0), at_ms=t(8, 15))], b4, c)
    assert su["s"] == -1 and su["origin_level"] == 3.10 and su["gap"] == (3.03, 3.05) and su["mid"] == 3.04, su
    b4[t(9, 0)] = (3.09, 3.12, 3.08, 3.11)
    su = find_setup(d, [NS(direction="down", ref_ms=t(6, 30), formed_ms=t(8, 0), at_ms=t(8, 15))], b4, c)
    assert su["cancel"] == t(9, 15)  # a 15M close beyond the origin level
    mm = [(t(8, 15) + k * M1, *r) for k, r in enumerate([(3.0, 3.041, 3.0, 3.03), (3.03, 3.03, 2.97, 2.98)])]
    x = version_a({**su, "start": t(8, 15)}, mm, {m[0]: i for i, m in enumerate(mm)}, Counter())
    assert x["side"] == "sell" and x["entry"] == 3.04 and x["stop"] == 3.06 and x["target"] == 2.98 and x["kind"] == "target", x
    assert find_setup(d, [NS(direction="up", ref_ms=t(6, 30), formed_ms=t(12, 0), at_ms=t(12, 15))], b, c) is None  # outside the session
    su = {"day": d, "s": 1, "start": t(8, 15), "deadline": t(11, 30), "cancel": None, "gap": (2.95, 2.97), "mid": 2.96, "origin_level": 2.9, "choch_ms": t(8, 0), "ref_ms": t(6, 30)}
    def mins(rows, start):
        return [(start + k * M1, *r) for k, r in enumerate(rows)]
    def A(rows, s=None):
        mm = mins(rows, t(8, 15))
        return version_a(s or su, mm, {m[0]: i for i, m in enumerate(mm)}, Counter())
    x = A([(3.0, 3.0, 2.96, 2.98)])
    assert x is None  # reaches the midpoint, does not trade through
    x = A([(3.0, 3.0, 2.959, 2.98), (2.98, 3.03, 2.97, 3.02)])
    assert x and x["entry"] == 2.96 and x["stop"] == 2.94 and x["stop_ticks"] == 20 and x["target"] == 3.02 and x["kind"] == "target"
    assert abs(x["r"] - (.06 - (2.96 + 3.02) * FEE) / .02) < 1e-9  # no slippage on a limit entry and a limit target
    x = A([(3.0, 3.0, 2.93, 2.98)])  # the fill candle reaches the stop
    assert x["kind"] == "stop" and x["exit"] == 2.94
    x = A([(3.0, 3.0, 2.959, 2.98), (2.98, 3.03, 2.93, 3.0)])  # both in a candle: stop
    assert x["kind"] == "stop"
    wide = {**su, "gap": (2.90, 2.97), "mid": 2.935}
    x = A([(3.0, 3.0, 2.934, 2.98), (2.98, 2.98, 2.97, 2.98)], wide)
    assert x["stop_ticks"] == 36 and x["stop"] == 2.899 and x["target"] == 3.043 and x["kind"] == "time"  # far edge minus a tick, past the minimum
    x = A([(3.0, 3.0, 2.97, 2.98), (2.98, 2.98, 2.95, 2.97)], {**su, "cancel": t(8, 16)})
    assert x is None  # cancelled first
    th = date(2026, 7, 2)
    su_th = {**su, "day": th, "start": ms(th, 10, 14), "deadline": ms(th, 11, 30)}
    rows = [(3.0, 3.0, 2.97, 2.98)] + [(3.0, 3.0, 2.959, 2.98)] * 30
    mm = mins(rows, ms(th, 10, 14))
    x = version_a(su_th, mm, {m[0]: i for i, m in enumerate(mm)}, Counter())
    assert x is None  # Thursday 10:15 to 10:45: no fill
    # B: touch at 08:16, 3M CHoCH candle 08:21 to 08:24 closes 2.985
    mm = mins([(3.0, 3.0, 2.99, 2.99), (2.99, 2.99, 2.96, 2.97), (2.97, 2.97, 2.95, 2.96), (2.96, 2.97, 2.96, 2.97), (2.97, 2.975, 2.965, 2.97), (2.97, 2.98, 2.97, 2.975), (2.975, 2.98, 2.97, 2.98), (2.98, 2.99, 2.98, 2.985), (2.985, 2.985, 2.98, 2.985), (2.985, 2.99, 2.98, 2.985)], t(8, 15))
    m3 = {t(8, 15): (3.0, 3.0, 2.95, 2.96), t(8, 18): (2.96, 2.975, 2.96, 2.975), t(8, 21): (2.975, 2.99, 2.97, 2.985)}
    e3 = NS(direction="up", formed_ms=t(8, 21), at_ms=t(8, 24))
    x = version_b(su, mm + [(t(8, 25), 2.985, 2.99, 2.98, 2.985)], {m[0]: i for i, m in enumerate(mm + [(t(8, 25), 2.985, 2.99, 2.98, 2.985)])}, [e3], m3, Counter())
    assert x and x["entry"] == 2.985 and x["stop_ticks"] == 36 and x["stop"] == 2.949, x
    assert version_b(su, mm, {m[0]: i for i, m in enumerate(mm)}, [NS(direction="down", formed_ms=t(8, 21), at_ms=t(8, 24))], m3, Counter()) is None  # wrong direction
    print("checks passed")


def load(last_exclusive):
    from bots.tradegenome_sentinel import definition
    from bots.tradegenome_sentinel.data.aggregate import aggregate
    from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
    from bots.tradegenome_sentinel.data.session_series import build
    from bots.tradegenome_sentinel.instrument import pipeline, profile
    from bots.tradegenome_sentinel.state.structure_events import CHOCH, classify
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
    filled, syn = pipeline.fill_no_trade(profile.get("natgas"), m1)
    keys = sorted(filled)
    start, end = keys[0], keys[-1] + timedelta(minutes=1)
    with definition.active(definition.LQ05):
        ag = {tf: aggregate(filled, tf) for tf in (Timeframe.M3, Timeframe.M15)}
        s3, s15 = build(Timeframe.M3, filled, ag, end, start=start), build(Timeframe.M15, filled, ag, end, start=start)
        def events(series):
            return [NS(direction=e.direction, ref_ms=int(e.ref_opened_at.timestamp() * 1000), formed_ms=int(e.formed_at.timestamp() * 1000), at_ms=int(e.confirmed_at.timestamp() * 1000))
                    for e in classify(series) if e.label == CHOCH and e.status == "confirmed" and e.ref_opened_at is not None]
        e3, e15 = events(s3), events(s15)
    def bars(series):
        return {int(e.opened_at.timestamp() * 1000): (float(e.bar.open), float(e.bar.high), float(e.bar.low), float(e.bar.close)) for e in series.entries if e.bar is not None and e.valid}
    minutes = [(int(k.timestamp() * 1000), float(filled[k].open), float(filled[k].high), float(filled[k].low), float(filled[k].close)) for k in keys]
    return minutes, e3, e15, bars(s3), bars(s15), len(syn)


def main():
    checks()
    if "--checks" in sys.argv:
        return
    minutes, e3, e15, b3, b15, syn = load(SEAL)
    assert {e.direction for e in e15} == {"up", "down"}, {e.direction for e in e15}
    assert minutes[-1][0] < int(SEAL.timestamp() * 1000)
    at = {m[0]: i for i, m in enumerate(minutes)}
    first, last = (datetime.fromtimestamp(minutes[k][0] / 1000, UTC).astimezone(NY).date() for k in (0, -1))
    count, ra, rb, d = Counter(), [], [], first
    while d <= last:
        day, d = d, d + timedelta(days=1)
        if day.weekday() >= 5:
            continue
        count["weekdays"] += 1
        su = find_setup(day, e15, b15, count)
        if not su:
            continue
        a = version_a(su, minutes, at, count)
        if a:
            ra.append(a)
        b = version_b(su, minutes, at, e3, b3, count)
        if b:
            rb.append(b)
    out = {"data": {"first": first.isoformat(), "last": last.isoformat(), "minutes": len(minutes), "filled_minutes": syn, "choch_15m": len(e15), "choch_3m": len(e3)}, "funnel": dict(count), "A": score(ra), "B": score(rb)}
    for k in ("A", "B"):
        s = out[k]
        out[k + "_pass_numbers"] = bool(s["n"] >= 20 and s["net_r"] > 0 and s["net_r_2ticks"] > 0)
    print(json.dumps(out, indent=1))
    res = HERE.parent / "results"
    res.mkdir(exist_ok=True)
    (res / "build_check.json").write_text(json.dumps({**out, "trades": ra + rb}, indent=1, default=str), encoding="utf-8", newline="\n")


if __name__ == "__main__":
    main()
