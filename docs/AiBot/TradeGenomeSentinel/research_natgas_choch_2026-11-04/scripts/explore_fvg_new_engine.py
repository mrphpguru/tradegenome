"""Natural gas: the same FVG search as explore_fvg.py, on breaks from the new structure engine trader-structure-0.2 (feat/silver) instead of struct-0.1. Exploration on seen data, read-only, no orders.
A close that flips BULLISH and BEARISH counts as CHoCH; a break that continues the trend counts as a continuation, in the "CHoCH+MSS" trigger's place. Start of the move = the protected level the break created.
Each break is taken as known at its close. A later failed_break correction is not used, because it was not known then. Usage: explore_fvg_new_engine.py events.json
"""
from __future__ import annotations

import json
import sys
import time
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import guard  # noqa: E402

import numpy as np  # noqa: E402

import explore_combos as E  # noqa: E402
import explore_fvg as F  # noqa: E402
from backtest import M15  # noqa: E402

DAY = 86_400_000


def side(state):
    return 1 if "BULLISH" in state else -1 if "BEARISH" in state else 0


def new_events(raw, T, X):
    closes, ema, e, a = {}, {}, None, 2 / 97
    first_k = int(T[0]) // M15 * M15
    for k in range(first_k, int(T[-1]) + 1, M15):
        i = int(np.searchsorted(T, k + M15)) - 1
        if i >= 0 and T[i] >= k:
            closes[k] = float(X[i])
            e = closes[k] if e is None else e + a * (closes[k] - e)
            ema[k] = e
    keys = sorted(closes)
    seen, seen_day, out = set(), set(), []
    for x in sorted((r for r in raw if r["type"] == "break"), key=lambda r: r["known_ms"]):
        at = x["known_ms"]
        if at in seen or at > int(T[-1]):
            continue
        seen.add(at)
        s = side(x["state_after"])
        if not s:
            continue
        before = side(x["state_before"])
        level = (x["protected_after"]["low"] if s == 1 else x["protected_after"]["high"])
        if level is None:
            continue
        level = float(level)
        flip = before != s
        day = (at - 1) // DAY * DAY
        first = False
        if flip and day not in seen_day:
            seen_day.add(day)
            first = True
        at_i = int(np.searchsorted(T, at))
        if at_i >= len(T):
            continue
        end_i = int(np.searchsorted(T, day + DAY))
        t = at - M15
        i = np.searchsorted(keys, at)
        while i < len(keys) and keys[i] < day + DAY:
            k = keys[i]
            if (s == 1 and closes[k] < level) or (s == -1 and closes[k] > level):
                end_i = min(end_i, int(np.searchsorted(T, k + M15)))
                break
            i += 1
        out.append({"label": "CHoCH" if flip else "MSS", "first": first, "s": s, "at": at, "at_i": at_i, "end_i": end_i, "level": level, "atr3": None, "atr15": None, "gaps": {5: None, 10: None}, "strength": 0.0, "trend": 1 if float(x["close"]) > ema.get(t, float(x["close"])) else -1})
    return out


def main():
    guard.start()
    raw = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8"))
    load = E.load_cache

    def swapped():
        T, O, H, L, X, blocked, _ = load()
        return T, O, H, L, X, blocked, new_events(raw, T, X)

    E.load_cache = swapped
    lab = F.Lab()
    flips = sum(e["label"] == "CHoCH" for _, e in lab.events)
    print("events", len(lab.events), "flips", flips, "continuations", len(lab.events) - flips, "FVGs", sum(len(v) for v in lab.cands.values()), flush=True)
    seeds = [np.random.default_rng(2000 + i).choice([-1, 1], size=lab.size) for i in range(F.SEEDS)]
    base = {"fset": (1, False, 0, 0, None), "entry": "mid", "wait": None, "stop": "origin", "target": 1, "trigger": "all CHoCH", "session": "all day"}
    tests = [("Base, flips", {}), ("Flips and continuations", {"trigger": "CHoCH+MSS"}), ("First flip of the day", {"trigger": "first CHoCH"}), ("Not inside", {"fset": (1, True, 0, 0, None)}), ("Gap 5", {"fset": (5, False, 0, 0, None)}), ("Session 18:00-23:00", {"session": "18:00-23:00"}), ("Stop first candle", {"stop": "A"}), ("Stop second candle", {"stop": "B"}), ("Stop 1 ATR3", {"stop": "1ATR3"})]
    tests += [(f"Not inside, 18:00-23:00, {t}R", {"fset": (1, True, 0, 0, None), "session": "18:00-23:00", "target": t}) for t in (1, 1.5, 2, 3)]
    tests += [(f"Not inside, all day, {t}R, flips and continuations", {"fset": (1, True, 0, 0, None), "target": t, "trigger": "CHoCH+MSS"}) for t in (1, 2, 3)]
    single = []
    for name, change in tests:
        spec = {**base, **change}
        real = F.one(lab, spec, lab.real_sides)
        others = [F.one(lab, spec, x)["total"] for x in seeds]
        single.append({"test": name, **real, "random_median": round(float(np.median(others)), 1), "random_at_or_above": sum(v >= real["total"] for v in others)})
        print(single[-1], flush=True)
    out = HERE.parent / "results" / "explore_fvg_new_engine.json"
    result = {"built_utc": datetime.now(UTC).isoformat(), "note": "Exploration on seen data, 1 Apr to 3 Nov 2026. Same protocol as explore_fvg.py.", "single": single, "random": []}
    out.write_text(json.dumps(result, indent=1), encoding="utf-8", newline="\n")
    t1 = time.time()
    rows = F.search(lab, lab.real_sides)
    print("real search seconds", round(time.time() - t1), "positive on Apr-Jul", len(rows), f"peak {guard.peak_mb():.0f} MB, free {guard.free_gb():.1f} GB", flush=True)
    result["real"] = E.digest(rows)
    result["top"] = sorted(rows, key=lambda x: -x["dev_t"])[:100]
    result["both"] = sorted((x for x in rows if x["hold_n"] >= 10 and x["hold_r"] > 0), key=lambda x: -(x["dev_r"] + x["hold_r"]))[:500]
    del rows
    print(result["real"], flush=True)
    out.write_text(json.dumps(result, indent=1), encoding="utf-8", newline="\n")
    for seed, sides in enumerate(seeds):
        d = E.digest(F.search(lab, sides))
        result["random"].append(d)
        print("random", seed, f"free {guard.free_gb():.1f} GB", flush=True)
        out.write_text(json.dumps(result, indent=1), encoding="utf-8", newline="\n")
    print("SEARCH DONE", f"peak {guard.peak_mb():.0f} MB", flush=True)


if __name__ == "__main__":
    main()
