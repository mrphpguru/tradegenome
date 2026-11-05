"""Owner idea from the 4 Nov review: use the 3M FVG that forms just after the 15M CHoCH or MSS, not one inside the move before it. Exploration on seen data, read-only, no orders.
The gap counts once its third candle has closed at or after the break. The limit sits at its middle and can fill only after that candle. Stop 1 tick beyond the start of the move. Cancelled at the end of the CoinDCX day or a 15M close beyond the start of the move.
"""
from __future__ import annotations

import json
import math
import sys
from bisect import bisect_left
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import prepare_cache as P  # noqa: E402  (starts the memory guard)

import numpy as np  # noqa: E402

import build_days as B  # noqa: E402
import explore_combos as E  # noqa: E402
from backtest import M3, TICK  # noqa: E402

SPLIT = E.SPLIT
LAST_DAY = int(datetime(2026, 11, 4, tzinfo=UTC).timestamp() * 1000)
GAPS = (1, 2, 3, 5)
SEEDS = 20


def ist(ms):
    m = (ms // 60000 + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def first_gap_after(ev, b3, keys3, T, min_gap):
    s, end_ms = ev["s"], int(T[min(ev["end_i"], len(T) - 1)])
    i = bisect_left(keys3, ev["at"] - 2 * M3)
    while i < len(keys3) and keys3[i] + 3 * M3 <= end_ms:
        k = keys3[i]
        mid_k, c = k + M3, k + 2 * M3
        if c >= ev["at"] and mid_k in b3 and c in b3:
            low, high = (b3[k][1], b3[c][2]) if s == 1 else (b3[c][1], b3[k][2])
            if round((high - low) / TICK) >= min_gap:
                return {"low": low, "high": high, "ready": c + M3}
        i += 1
    return None


def plan(sim, ev, gap):
    s = ev["s"]
    m = (gap["low"] + gap["high"]) / 2 / TICK
    price = round((math.floor(round(m, 6)) if s == 1 else math.ceil(round(m, 6))) * TICK, 3)
    stop = round(ev["level"] - s * TICK, 3)
    d = round(s * (price - stop) / TICK)
    if d < 1:
        return None
    a, z = int(np.searchsorted(sim.T, gap["ready"])), ev["end_i"]
    if z <= a:
        return None
    hit = (sim.L[a:z] <= price - TICK) if s == 1 else (sim.H[a:z] >= price + TICK)
    hit = hit & ~sim.blocked[a:z]
    j = int(hit.argmax())
    if not hit[j]:
        return None
    return {"fill": a + j, "entry": price, "stop": stop, "ticks": d}


def table(sim, gaps_by_size, target, sides=None):
    n = len(sim.events)
    r, fi, xi = np.full(n, np.nan), np.full(n, -1, dtype=np.int64), np.full(n, -1, dtype=np.int64)
    for k, p in gaps_by_size.items():
        s = int(sides[k]) if sides is not None else sim.events[k]["s"]
        res = sim.run(s, p["fill"], p["entry"], p["ticks"], target, None, False)
        if res is not None:
            r[k], xi[k] = res[0], res[2]
            fi[k] = p["fill"]
    return r, fi, xi


def score(sim, r, fi, xi, mask):
    dev_line = int(np.searchsorted(sim.T, SPLIT))
    have = ~np.isnan(r) & mask
    order = np.argsort(fi, kind="stable")
    keep = np.array(E.greedy(order[have[order]].tolist(), fi, xi), dtype=np.int64)
    if len(keep) == 0:
        return {"n": 0, "dev_n": 0, "dev_r": 0.0, "hold_n": 0, "hold_r": 0.0, "won": 0.0, "total": 0.0}
    dev, hold = keep[fi[keep] < dev_line], keep[fi[keep] >= dev_line]
    return {"n": len(keep), "dev_n": len(dev), "dev_r": round(float(r[dev].sum()), 1), "hold_n": len(hold), "hold_r": round(float(r[hold].sum()), 1), "won": round(100 * float((r[keep] > 0).mean()), 1), "total": round(float(r[keep].sum()), 1)}


def main():
    P.CUT = 2 ** 62
    kept = {}
    load = B.load

    def capture():
        kept["all"] = load()
        return kept["all"]

    B.load = capture
    data = P.prepare()
    _, marks, _, b3, _, _, _ = kept.pop("all")
    sim = E.Sim(data)
    keys3 = sorted(b3)
    plans = {g: {} for g in GAPS}
    for n, ev in enumerate(sim.events):
        if ev["label"] == "BOS":
            continue
        for g in GAPS:
            gap = first_gap_after(ev, b3, keys3, sim.T, g)
            p = plan(sim, ev, gap) if gap else None
            if p:
                plans[g][n] = {**p, "low": gap["low"], "high": gap["high"], "ready": gap["ready"]}
    print("4 NOV, every signal, 1R target")
    for n, ev in enumerate(sim.events):
        if ev["label"] == "BOS" or not LAST_DAY < ev["at"] <= LAST_DAY + B.DAY:
            continue
        print(ist(ev["at"]), ev["label"], "buy" if ev["s"] == 1 else "sell", "start of move", ev["level"])
        for g in GAPS:
            p = plans[g].get(n)
            if not p:
                print("  gap", g, "no fill")
                continue
            res = sim.run(ev["s"], p["fill"], p["entry"], p["ticks"], 1, None, False)
            print("  gap", g, f"zone {p['low']}-{p['high']} known {ist(p['ready'])} entry {p['entry']} stop {p['stop']} ({p['ticks']} ticks) filled {ist(int(sim.T[p['fill']]))}", "exit", ist(int(sim.T[res[2]])), "r", round(res[0], 2))
    review = HERE.parent / "results" / "review_2026-11-04.json"
    doc = json.loads(review.read_text(encoding="utf-8"))
    for row in doc["rows"]:
        n = next(i for i, e in enumerate(sim.events) if e["at"] // 1000 == row["at"] and e["label"] == row["label"])
        p = plans[1].get(n)
        row.pop("after", None)
        if p:
            ev = sim.events[n]
            res = sim.run(ev["s"], p["fill"], p["entry"], p["ticks"], 1, None, False)
            row["after"] = {"gap": [p["low"], p["high"]], "ready_ist": ist(p["ready"]), "entry": p["entry"], "stop": p["stop"], "stop_ticks": p["ticks"], "target": round(p["entry"] + ev["s"] * p["ticks"] * TICK, 3), "fill": int(sim.T[p["fill"]]) // 1000, "fill_ist": ist(int(sim.T[p["fill"]])), "exit": int(sim.T[res[2]]) // 1000, "exit_ist": ist(int(sim.T[res[2]])), "r": round(res[0], 2), "usdt": round(res[0] * p["ticks"] * TICK * 100, 2)}
    review.write_text(json.dumps(doc, separators=(",", ":")), encoding="utf-8", newline="\n")
    labels = np.array([e["label"] for e in sim.events])
    first = np.array([e["first"] for e in sim.events])
    at = np.array([e["at"] for e in sim.events])
    trig = {"first CHoCH": first, "all CHoCH": labels == "CHoCH", "CHoCH+MSS": (labels == "CHoCH") | (labels == "MSS")}
    upto = at <= LAST_DAY
    ist_min = ((sim.T // 60000 + 330) % 1440).astype(np.int32)
    seeds = [np.random.default_rng(1000 + i).choice([-1, 1], size=len(sim.events)) for i in range(SEEDS)]
    rows = []
    for g in GAPS:
        for target in (1, 2):
            base = table(sim, plans[g], target)
            rand = [table(sim, plans[g], target, x) for x in seeds]
            for tn, tm in trig.items():
                for sn, (a, z) in (("all day", (0, 1440)), ("18:00-23:00", (1080, 1380))):
                    def mask(fi):
                        fill_min = np.where(fi >= 0, ist_min[np.clip(fi, 0, None)], -1)
                        return tm & upto & (fill_min >= a) & (fill_min < z)
                    real = score(sim, *base, mask(base[1]))
                    others = [score(sim, *x, mask(x[1]))["total"] for x in rand]
                    rows.append({"gap": g, "target": target, "trigger": tn, "session": sn, **real, "random_median": round(float(np.median(others)), 1), "random_at_or_above": sum(v >= real["total"] for v in others)})
                    print(rows[-1], flush=True)
    (HERE.parent / "results" / "explore_gap_after.json").write_text(json.dumps({"built_utc": datetime.now(UTC).isoformat(), "note": "Exploration on seen data, 1 Apr to 3 Nov 2026. Idea came from reviewing 4 Nov.", "random_runs": SEEDS, "rows": rows}, indent=1), encoding="utf-8", newline="\n")
    print("peak MB", round(P.guard.peak_mb()))


if __name__ == "__main__":
    main()
