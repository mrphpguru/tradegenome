"""Natural gas: which FVG conditions and stops reduce losing trades and stop size. Owner review of 4 Nov 2026. Exploration on seen data, read-only, no orders.

Setup: 15M CHoCH or MSS, then the first valid 3M FVG whose third candle opens at or after the break. Limit in the FVG, fills only after the third candle closes. Cancelled at the end of the CoinDCX day or a 15M close beyond the start of the move.
Conditions: smallest gap; third candle not inside the second (owner); second candle body against ATR; second candle close position; age after the break; limit life.
Stops: start of move, first candle, second candle, far edge of the gap (each 1 tick beyond), one 3M ATR. Stops under 5 ticks are not traded. Costs as explore_combos.py.

Set before results: choose on 1 Apr to 31 Jul by t-stat, needing 25 trades and a positive total. 1 Aug to 3 Nov only checks. The same search runs on random directions (same times, entries, stop and target distances), 20 seeds. Data after 3 Nov is not read here.
Usage: explore_fvg.py prepare | explore_fvg.py search
"""
from __future__ import annotations

import itertools
import json
import math
import sys
import time
from bisect import bisect_left
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import guard  # noqa: E402

import numpy as np  # noqa: E402

import explore_combos as E  # noqa: E402
from backtest import M3, TICK  # noqa: E402

BARS = E.CACHE / "bars3.npz"
MIN_STOP_TICKS = 5
MIN_GAPS = (1, 3, 5)
NOT_INSIDE = (False, True)
BODIES = (0, 0.5, 1.0)
CLOSES = (0, 0.6)
AGES = (None, 30, 60)
ENTRIES = ("mid", "near")
WAITS = (None, 30)
STOPS = ("origin", "A", "B", "far", "1ATR3")
TARGETS = (1, 1.5, 2, 3)
TRIGGERS = ("first CHoCH", "all CHoCH", "CHoCH+MSS")
SESSIONS = {"all day": (0, 1440), "05:30-13:30": (330, 810), "13:30-18:00": (810, 1080), "18:00-23:00": (1080, 1380), "13:30-23:00": (810, 1380)}
TRENDS = (0, 1, -1)
MIN_STOPS = (0, 10)
SEEDS = 20


def prepare():
    guard.start()
    import build_days as B
    import prepare_cache as P

    _, _, _, b3, _, _, _ = B.load()
    keys = sorted(k for k in b3 if k < P.CUT)
    np.savez(BARS, K=np.array(keys, dtype=np.int64), O=np.array([b3[k][0] for k in keys]), H=np.array([b3[k][1] for k in keys]), L=np.array([b3[k][2] for k in keys]), X=np.array([b3[k][3] for k in keys]))
    print("saved", len(keys), "3M candles, peak MB", round(guard.peak_mb()))


def wilder(keys, h, lo, x, n=14):
    out, atr, seed, prev_key, prev_close = {}, None, [], None, None
    for k, hi, low, c in zip(keys, h, lo, x):
        if prev_key is None or k != prev_key + M3:
            atr, seed, prev_close = None, [], None
        tr = hi - low if prev_close is None else max(hi - low, abs(hi - prev_close), abs(low - prev_close))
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


class Lab:
    def __init__(self):
        data = E.load_cache()
        self.sim = E.Sim(data)
        self.events = [(n, e) for n, e in enumerate(self.sim.events) if e["label"] in ("CHoCH", "MSS")]
        self.size = len(self.sim.events)
        with np.load(BARS) as f:
            self.keys, o, h, lo, x = f["K"].tolist(), f["O"].tolist(), f["H"].tolist(), f["L"].tolist(), f["X"].tolist()
        self.bars = {k: (a, b, c, d) for k, a, b, c, d in zip(self.keys, o, h, lo, x)}
        self.atr = wilder(self.keys, h, lo, x)
        self.cands = {n: self.candidates(e) for n, e in self.events}
        self.picks, self.fills, self.runs = {}, {}, {}
        T = self.sim.T
        self.ist = ((T // 60000 + 330) % 1440).astype(np.int32)
        self.dev_line = int(np.searchsorted(T, E.SPLIT))
        labels = np.array([e["label"] for e in self.sim.events])
        first = np.array([e["first"] for e in self.sim.events])
        self.trig = {"first CHoCH": first, "all CHoCH": labels == "CHoCH", "CHoCH+MSS": (labels == "CHoCH") | (labels == "MSS")}
        self.trend = np.array([e["trend"] for e in self.sim.events])
        self.real_sides = np.array([e["s"] for e in self.sim.events])

    def candidates(self, ev):
        s, T, out = ev["s"], self.sim.T, []
        end = int(T[min(ev["end_i"], len(T) - 1)])
        i = bisect_left(self.keys, ev["at"] - 2 * M3)
        while i < len(self.keys):
            k = self.keys[i]
            i += 1
            if k + 3 * M3 > end:
                break
            b, c = self.bars.get(k + M3), self.bars.get(k + 2 * M3)
            if b is None or c is None or k + 2 * M3 < ev["at"]:
                continue
            a = self.bars[k]
            low, high = (a[1], c[2]) if s == 1 else (c[1], a[2])
            gap = round((high - low) / TICK)
            if gap < 1:
                continue
            atr = self.atr.get(k + 2 * M3)
            rng = b[1] - b[2]
            pos = 0.0 if rng <= 0 else ((b[3] - b[2]) if s == 1 else (b[1] - b[3])) / rng
            out.append({"gap": gap, "low": low, "high": high, "ready": k + 3 * M3, "age": (k + 3 * M3 - ev["at"]) / 60000, "inside": c[1] <= b[1] and c[2] >= b[2], "body": abs(b[3] - b[0]) / atr if atr else 0.0, "pos": pos, "atr": atr, "a_stop": round((a[2] if s == 1 else a[1]) - s * TICK, 3), "b_stop": round((b[2] if s == 1 else b[1]) - s * TICK, 3)})
        return out

    def pick(self, fset):
        if fset not in self.picks:
            gap, not_inside, body, close, age = fset
            res = {}
            for n, _ in self.events:
                for j, c in enumerate(self.cands[n]):
                    if c["gap"] >= gap and not (not_inside and c["inside"]) and c["body"] >= body and c["pos"] >= close and (age is None or c["age"] <= age):
                        res[n] = j
                        break
            self.picks[fset] = res
        return self.picks[fset]

    def fill(self, n, j, entry, wait):
        key = (n, j, entry, wait)
        if key in self.fills:
            return self.fills[key]
        sim, ev, c = self.sim, sim_ev(self, n), self.cands[n][j]
        s = ev["s"]
        if entry == "mid":
            m = round((c["low"] + c["high"]) / 2 / TICK, 6)
            price = round((math.floor(m) if s == 1 else math.ceil(m)) * TICK, 3)
        else:
            price = c["high"] if s == 1 else c["low"]
        a = int(np.searchsorted(sim.T, c["ready"]))
        z = ev["end_i"] if wait is None else min(ev["end_i"], a + wait)
        res = None
        if z > a:
            hit = (sim.L[a:z] <= price - TICK) if s == 1 else (sim.H[a:z] >= price + TICK)
            hit = hit & ~sim.blocked[a:z]
            i = int(hit.argmax())
            if hit[i]:
                res = (a + i, price)
        self.fills[key] = res
        return res

    def distance(self, n, j, price, stop):
        ev, c = sim_ev(self, n), self.cands[n][j]
        s = ev["s"]
        if stop == "origin":
            px = round(ev["level"] - s * TICK, 3)
        elif stop == "A":
            px = c["a_stop"]
        elif stop == "B":
            px = c["b_stop"]
        elif stop == "far":
            px = round((c["low"] if s == 1 else c["high"]) - s * TICK, 3)
        else:
            if c["atr"] is None:
                return None
            px = round(price - s * max(1, math.ceil(round(c["atr"] / TICK, 6))) * TICK, 3)
        d = round(s * (price - px) / TICK)
        return d if d >= MIN_STOP_TICKS else None

    def table(self, fset, entry, wait, stop, target, sides):
        n_ev = self.size
        r, fi, xi, st = np.full(n_ev, np.nan), np.full(n_ev, -1, dtype=np.int64), np.full(n_ev, -1, dtype=np.int64), np.zeros(n_ev)
        for n, j in self.pick(fset).items():
            f = self.fill(n, j, entry, wait)
            if f is None:
                continue
            d = self.distance(n, j, f[1], stop)
            if d is None:
                continue
            s = int(sides[n])
            key = (s, f[0], f[1], d, target)
            res = self.runs.get(key, 0)
            if res == 0:
                res = self.sim.run(s, f[0], f[1], d, target, None, False)
                self.runs[key] = res
            if res is not None:
                r[n], xi[n] = res[0], res[2]
                fi[n], st[n] = f[0], d
        return r, fi, xi, st

    def keep(self, r, fi, xi, mask):
        have = ~np.isnan(r) & mask
        order = np.argsort(fi, kind="stable")
        return np.array(E.greedy(order[have[order]].tolist(), fi, xi), dtype=np.int64)


def sim_ev(lab, n):
    return lab.sim.events[n]


def search(lab, sides):
    rows = []
    fsets = list(itertools.product(MIN_GAPS, NOT_INSIDE, BODIES, CLOSES, AGES))
    for fset, entry, wait, stop, target in itertools.product(fsets, ENTRIES, WAITS, STOPS, TARGETS):
        r, fi, xi, st = lab.table(fset, entry, wait, stop, target, sides)
        have = ~np.isnan(r)
        if have.sum() < E.MIN_DEV_TRADES:
            continue
        fill_min = np.where(fi >= 0, lab.ist[np.clip(fi, 0, None)], -1)
        is_dev = fi < lab.dev_line
        for tn, (sn, (a, z)), tr, ms in itertools.product(TRIGGERS, SESSIONS.items(), TRENDS, MIN_STOPS):
            mask = have & lab.trig[tn] & (fill_min >= a) & (fill_min < z)
            if tr:
                mask = mask & (sides * lab.trend == tr)
            if ms:
                mask = mask & (st >= ms)
            if (mask & is_dev).sum() < E.MIN_DEV_TRADES or r[mask & is_dev].sum() <= 0:
                continue
            keep = lab.keep(r, fi, xi, mask)
            if len(keep) == 0:
                continue
            dev, hold = keep[is_dev[keep]], keep[~is_dev[keep]]
            if len(dev) < E.MIN_DEV_TRADES:
                continue
            v = r[dev]
            total = float(v.sum())
            if total <= 0:
                continue
            sd = float(v.std(ddof=1))
            t = total / len(v) / sd * math.sqrt(len(v)) if sd else 0.0
            rows.append({"gap": fset[0], "not_inside": fset[1], "body": fset[2], "close": fset[3], "age": fset[4], "entry": entry, "wait": wait, "stop": stop, "target": target, "trigger": tn, "session": sn, "trend": tr, "min_stop": ms,
                         "dev_n": len(dev), "dev_r": round(total, 1), "dev_won": round(100 * float((v > 0).mean()), 1), "dev_t": round(t, 2), "avg_stop": round(float(st[keep].mean()), 1),
                         "hold_n": len(hold), "hold_r": round(float(r[hold].sum()), 1), "hold_won": round(100 * float((r[hold] > 0).mean()), 1) if len(hold) else None})
    return rows


def streak(values):
    best = cur = 0
    for x in values:
        cur = cur + 1 if x <= 0 else 0
        best = max(best, cur)
    return best


def one(lab, spec, sides):
    r, fi, xi, st = lab.table(spec["fset"], spec["entry"], spec["wait"], spec["stop"], spec["target"], sides)
    fill_min = np.where(fi >= 0, lab.ist[np.clip(fi, 0, None)], -1)
    a, z = SESSIONS[spec["session"]]
    keep = lab.keep(r, fi, xi, lab.trig[spec["trigger"]] & (fill_min >= a) & (fill_min < z))
    if len(keep) == 0:
        return {"n": 0, "won": 0, "avg_stop": 0, "avg_loss_ticks": 0, "dev_r": 0, "hold_r": 0, "total": 0, "streak": 0}
    is_dev = fi[keep] < lab.dev_line
    return {"n": len(keep), "won": round(100 * float((r[keep] > 0).mean()), 1), "avg_stop": round(float(st[keep].mean()), 1), "dev_n": int(is_dev.sum()), "dev_r": round(float(r[keep][is_dev].sum()), 1), "hold_n": int((~is_dev).sum()), "hold_r": round(float(r[keep][~is_dev].sum()), 1), "total": round(float(r[keep].sum()), 1), "usdt_100": round(float((r[keep] * st[keep] * TICK * 100).sum()), 1), "streak": streak(r[keep].tolist())}


def main():
    if sys.argv[1] == "prepare":
        prepare()
        return
    guard.start()
    t0 = time.time()
    lab = Lab()
    print("loaded", len(lab.events), "events,", sum(len(v) for v in lab.cands.values()), "FVGs, seconds", round(time.time() - t0), f"peak {guard.peak_mb():.0f} MB", flush=True)
    random_sides = [np.random.default_rng(2000 + i).choice([-1, 1], size=lab.size) for i in range(SEEDS)]

    base = {"fset": (1, False, 0, 0, None), "entry": "mid", "wait": None, "stop": "origin", "target": 1, "trigger": "all CHoCH", "session": "all day"}
    tests = [("Base: first FVG after CHoCH, stop start of move, 1R", {})]
    tests += [("Gap at least 3 ticks", {"fset": (3, False, 0, 0, None)}), ("Gap at least 5 ticks", {"fset": (5, False, 0, 0, None)}), ("Third candle not inside second (owner)", {"fset": (1, True, 0, 0, None)}), ("Second candle body at least 0.5 ATR", {"fset": (1, False, 0.5, 0, None)}), ("Second candle body at least 1 ATR", {"fset": (1, False, 1.0, 0, None)}), ("Second candle closes in top 40% of its range", {"fset": (1, False, 0, 0.6, None)}), ("FVG within 30 min of break", {"fset": (1, False, 0, 0, 30)}), ("FVG within 60 min of break", {"fset": (1, False, 0, 0, 60)}), ("Limit lives 30 min", {"wait": 30}), ("Entry at near edge", {"entry": "near"}), ("Stop: first candle", {"stop": "A"}), ("Stop: second candle", {"stop": "B"}), ("Stop: far edge of gap", {"stop": "far"}), ("Stop: 1 x 3M ATR", {"stop": "1ATR3"}), ("Target 2R", {"target": 2}), ("Session 18:00-23:00", {"session": "18:00-23:00"})]
    single = []
    for name, change in tests:
        spec = {**base, **change}
        real = one(lab, spec, lab.real_sides)
        others = [one(lab, spec, x)["total"] for x in random_sides]
        single.append({"test": name, **real, "random_median": round(float(np.median(others)), 1), "random_at_or_above": sum(v >= real["total"] for v in others)})
        print(single[-1], flush=True)
    out = HERE.parent / "results" / "explore_fvg.json"
    result = {"built_utc": datetime.now(UTC).isoformat(), "note": "Exploration on seen data, 1 Apr to 3 Nov 2026. Chosen on Apr-Jul, checked on Aug-Nov.", "single": single, "random": []}
    out.write_text(json.dumps(result, indent=1), encoding="utf-8", newline="\n")
    t1 = time.time()
    rows = search(lab, lab.real_sides)
    print("real search seconds", round(time.time() - t1), "positive on Apr-Jul", len(rows), f"peak {guard.peak_mb():.0f} MB, free {guard.free_gb():.1f} GB", flush=True)
    result["real"] = E.digest(rows)
    result["top"] = sorted(rows, key=lambda x: -x["dev_t"])[:100]
    result["both"] = sorted((x for x in rows if x["hold_n"] >= 10 and x["hold_r"] > 0), key=lambda x: -(x["dev_r"] + x["hold_r"]))[:500]
    del rows
    print(result["real"], flush=True)
    for x in result["top"][:10]:
        print(x, flush=True)
    out.write_text(json.dumps(result, indent=1), encoding="utf-8", newline="\n")
    for seed, sides in enumerate(random_sides):
        t1 = time.time()
        d = E.digest(search(lab, sides))
        result["random"].append(d)
        print("random", seed, round(time.time() - t1), "s", d, f"peak {guard.peak_mb():.0f} MB, free {guard.free_gb():.1f} GB", flush=True)
        out.write_text(json.dumps(result, indent=1), encoding="utf-8", newline="\n")
    print("SEARCH DONE", f"peak {guard.peak_mb():.0f} MB", flush=True)


if __name__ == "__main__":
    main()
