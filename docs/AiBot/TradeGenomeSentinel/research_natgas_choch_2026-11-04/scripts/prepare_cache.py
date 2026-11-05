"""Builds the file cache for explore_combos.py: natural gas candles and structure events as plain numbers, through 3 Nov 2026, so the search never loads the database or the heavy candle objects. Read-only, no orders.
Then proves the cache: it must read back identical to what the database gave, and the search code on the cache must reproduce the known rule (results/days_atr_index.json) trade by trade. Any mismatch exits with 1 and removes the cache.
"""
from __future__ import annotations

import json
import sys
from bisect import bisect_left, bisect_right
from datetime import UTC, datetime
from pathlib import Path

import guard

guard.start()

import numpy as np  # noqa: E402

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import build_days as B  # noqa: E402
import explore_combos as E  # noqa: E402
from backtest import M3, M15, TICK, blackout  # noqa: E402

DAY = B.DAY
CUT = int(datetime(2026, 11, 4, tzinfo=UTC).timestamp() * 1000)


def wilder(bars: dict, step: int, n: int = 14) -> dict:
    out, prev_key, prev_close, atr, seed = {}, None, None, None, []
    for k in sorted(bars):
        _, h, lo, c = bars[k]
        if prev_key is None or k != prev_key + step:
            atr, seed, prev_close = None, [], None
        tr = h - lo if prev_close is None else max(h - lo, abs(h - prev_close), abs(lo - prev_close))
        if atr is None:
            seed.append(tr)
            if len(seed) == n:
                atr = sum(seed) / n
        else:
            atr = (atr * (n - 1) + tr) / n
        if atr is not None:
            out[k] = atr
        prev_key, prev_close = k, c
    return out


def newest_gap(origin, last_open, s, bars3, keys3, min_gap):
    i = bisect_right(keys3, last_open) - 1
    lo_i = bisect_left(keys3, origin)
    while i >= lo_i:
        k = keys3[i]
        mid_k, c = k + M3, k + 2 * M3
        if c <= last_open and mid_k in bars3 and c in bars3:
            low, high = (bars3[k][1], bars3[c][2]) if s == 1 else (bars3[c][1], bars3[k][2])
            if round((high - low) / TICK) >= min_gap:
                return low, high, bars3[mid_k][2] if s == 1 else bars3[mid_k][1]
        i -= 1
    return None


def prepare():
    minutes, marks, _, b3, b15, _, _ = B.load()
    minutes = [m for m in minutes if m[0] < CUT]
    marks = [m for m in marks if m["at"] < CUT]
    b3 = {k: v for k, v in b3.items() if k < CUT}
    b15 = {k: v for k, v in b15.items() if k < CUT}
    T = np.array([m[0] for m in minutes], dtype=np.int64)
    O, H, L, X = (np.array([m[i] for m in minutes]) for i in (1, 2, 3, 4))
    blocked = np.array([blackout(datetime.fromtimestamp(t / 1000, UTC).date(), t) for t in T.tolist()])
    keys3, keys15 = sorted(b3), sorted(b15)
    atr3, atr15 = wilder(b3, M3), wilder(b15, M15)
    ema, e, a = {}, None, 2 / 97
    for k in keys15:
        e = b15[k][3] if e is None else e + a * (b15[k][3] - e)
        ema[k] = e
    seen_day, events = set(), []
    for m in sorted(marks, key=lambda x: x["at"]):
        s = 1 if m["dir"] == "up" else -1
        day = (m["at"] - 1) // DAY * DAY
        first = False
        if m["label"] == "CHoCH" and day not in seen_day:
            seen_day.add(day)
            first = True
        span = keys15[bisect_left(keys15, m["ref"]):bisect_right(keys15, m["t"])]
        if not span or m["t"] not in b15:
            continue
        origin = min(span, key=lambda k: b15[k][2]) if s == 1 else max(span, key=lambda k: b15[k][1])
        level = b15[origin][2] if s == 1 else b15[origin][1]
        last_open = m["t"] + M15 - M3
        at_i = int(np.searchsorted(T, m["at"]))
        if at_i >= len(T):
            continue
        end_i = int(np.searchsorted(T, day + DAY))
        for k in keys15[bisect_right(keys15, m["t"]):bisect_left(keys15, day + DAY)]:
            if (s == 1 and b15[k][3] < level) or (s == -1 and b15[k][3] > level):
                end_i = min(end_i, int(np.searchsorted(T, k + M15)))
                break
        close = b15[m["t"]][3]
        a15 = atr15.get(m["t"])
        events.append({"label": m["label"], "first": first, "s": s, "at": m["at"], "at_i": at_i, "end_i": end_i, "level": level, "atr3": atr3.get(last_open), "atr15": a15,
                       "gaps": {g: newest_gap(origin, last_open, s, b3, keys3, g) for g in (5, 10)}, "strength": abs(close - m["price"]) / a15 if a15 else 0.0, "trend": 1 if close > ema[m["t"]] else -1})
    return T, O, H, L, X, blocked, events


def check_read_back(fresh, loaded) -> list[str]:
    bad = []
    for name, a, b in zip("T O H L X blocked".split(), fresh[:6], loaded[:6]):
        if a.dtype != b.dtype or not np.array_equal(a, b):
            bad.append(f"column {name} differs")
    if len(fresh[6]) != len(loaded[6]):
        bad.append("event count differs")
    for a, b in zip(fresh[6], loaded[6]):
        same = {k: a[k] for k in a if k != "gaps"} == {k: b[k] for k in b if k != "gaps"} and all((a["gaps"][g] is None) == (b["gaps"][g] is None) and (a["gaps"][g] is None or tuple(a["gaps"][g]) == tuple(b["gaps"][g])) for g in (5, 10))
        if not same:
            bad.append(f"event at {a['at']} differs")
            break
    return bad


def check_known_rule(data) -> list[str]:
    sim = E.Sim(data)
    known = {x["day"]: x for x in json.loads((HERE.parent / "results" / "days_atr_index.json").read_text(encoding="utf-8"))["days"] if x["status"] in ("win", "loss")}
    trig, _, _ = E.event_masks(sim.events)
    r, _, fi, xi, _ = sim.table()[("mid", 5, "B+0.5ATR3", 2, None)]
    mask = ~np.isnan(r) & trig["first CHoCH"]
    order = np.argsort(fi, kind="stable")
    keep = E.greedy(order[mask[order]].tolist(), fi, xi)
    mine = {datetime.fromtimestamp((sim.events[k]["at"] - 1) / 1000, UTC).date().isoformat(): (sim.events[k]["s"], round(float(r[k]), 2)) for k in keep}
    bad = []
    for day in sorted(set(mine) | set(known)):
        a, b = mine.get(day), known.get(day)
        if a is None or b is None or a[0] != (1 if b["side"] == "buy" else -1) or abs(a[1] - b["r"]) > 0.011:
            bad.append(f"{day}: cache {a}, known {None if b is None else (b['side'], b['r'])}")
    total, won = sum(v[1] for v in mine.values()), sum(v[1] > 0 for v in mine.values())
    print(f"known rule from the cache: {len(mine)} trades, {won} won, {total:.1f}R. Expected 34, 13, -2.9R.", flush=True)
    if (len(mine), won, round(total, 1)) != (34, 13, -2.9):
        bad.append("totals differ")
    return bad


def main():
    print(f"free memory at start {guard.free_gb():.1f} GB", flush=True)
    fresh = prepare()
    print(f"loaded from database: {len(fresh[0])} minutes, {len(fresh[6])} events, peak so far {guard.peak_mb():.0f} MB, free {guard.free_gb():.1f} GB", flush=True)
    E.save_cache(fresh)
    loaded = E.load_cache()
    bad = check_read_back(fresh, loaded) + check_known_rule(loaded)
    if bad:
        for line in bad:
            print("MISMATCH", line, flush=True)
        E.remove_cache()
        print("Cache removed. The search must not start.", flush=True)
        sys.exit(1)
    size = sum(p.stat().st_size for p in E.CACHE.iterdir()) / 2 ** 20
    print(f"CACHE OK: {size:.1f} MB on disk. Peak memory of this build {guard.peak_mb():.0f} MB, free {guard.free_gb():.1f} GB", flush=True)


if __name__ == "__main__":
    main()
