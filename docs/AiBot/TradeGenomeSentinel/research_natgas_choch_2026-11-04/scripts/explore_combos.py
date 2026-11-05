"""Natural gas: search about 100,000 combinations of trigger, entry, stop, target and filters. Owner asked 4 Nov 2026 to play with the data until a profit structure appears.
Exploration, read-only, no orders. Set before results: choose on 1 Apr to 31 Jul only by t-stat, needing 25 trades and a positive total. 1 Aug to 3 Nov only checks.
The same search runs on random directions (same times, entries, stop and target distances) so the real result can be compared with what luck finds.
Reads only the file cache built and proven by prepare_cache.py, never the database. Saves after each random run and carries on from there if run again.
Usage: explore_combos.py [random_seeds]
"""
from __future__ import annotations

import itertools
import json
import math
import sys
import time
from datetime import UTC, datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import guard  # noqa: E402

import numpy as np  # noqa: E402

from backtest import FEE, TICK  # noqa: E402

CACHE = HERE.parent / "cache"
SPLIT = int(datetime(2026, 8, 1, tzinfo=UTC).timestamp() * 1000)
MIN_DEV_TRADES = 25
HORIZON = 14_400
ENTRIES = [("mid", 5), ("mid", 10), ("near", 5), ("near", 10), ("market", 0)]
STOPS = ["B+0.5ATR3", "B+1ATR3", "origin+1", "1ATR15", "2ATR15"]
TARGETS = [1, 1.5, 2, 3, 4]
TIME_LIMITS = [None, 240]
TRIGGERS = ["first CHoCH", "all CHoCH", "CHoCH+MSS", "MSS", "BOS"]
SESSIONS = {"all day": (0, 1440), "05:30-13:30": (330, 810), "13:30-18:00": (810, 1080), "18:00-23:00": (1080, 1380), "13:30-23:00": (810, 1380)}
STRENGTHS = [0, 0.25, 0.5]
TRENDS = [0, 1, -1]
MIN_STOPS = [0, 10]


def save_cache(data):
    T, O, H, L, X, blocked, events = data
    CACHE.mkdir(exist_ok=True)
    (CACHE / ".gitignore").write_text("*\n", encoding="utf-8", newline="\n")
    np.savez(CACHE / "candles.npz", T=T, O=O, H=H, L=L, X=X, blocked=blocked)
    (CACHE / "events.json").write_text(json.dumps(events, separators=(",", ":")), encoding="utf-8", newline="\n")


def load_cache():
    with np.load(CACHE / "candles.npz") as f:
        arrays = [f[k] for k in ("T", "O", "H", "L", "X", "blocked")]
    events = json.loads((CACHE / "events.json").read_text(encoding="utf-8"))
    for e in events:
        e["gaps"] = {int(g): v for g, v in e["gaps"].items()}
    return (*arrays, events)


def remove_cache():
    for f in CACHE.iterdir():
        f.unlink()
    CACHE.rmdir()


def net(s, entry, px, risk, entry_slip, exit_slip):
    e, x = entry + s * entry_slip, px - s * exit_slip
    return (s * (x - e) - (e + x) * FEE) / risk


class Sim:
    def __init__(self, data):
        self.T, self.O, self.H, self.L, self.X, self.blocked, self.events = data
        self.fills = {}

    def fill(self, n, ev, kind, gap_min):
        key = (n, kind, gap_min)
        if key in self.fills:
            return self.fills[key]
        s, res = ev["s"], None
        if kind == "market":
            res = (ev["at_i"], round(float(self.O[ev["at_i"]]), 3), None)
        else:
            gap = ev["gaps"][gap_min]
            if gap is not None:
                if kind == "mid":
                    m = (gap[0] + gap[1]) / 2 / TICK
                    price = round((math.floor(round(m, 6)) if s == 1 else math.ceil(round(m, 6))) * TICK, 3)
                else:
                    price = gap[1] if s == 1 else gap[0]
                a, z = ev["at_i"], ev["end_i"]
                if z > a:
                    hit = (self.L[a:z] <= price - TICK) if s == 1 else (self.H[a:z] >= price + TICK)
                    hit &= ~self.blocked[a:z]
                    i = int(hit.argmax())
                    if hit[i]:
                        res = (a + i, price, gap[2])
        self.fills[key] = res
        return res

    def stop_distance(self, ev, stop, entry, b):
        s = ev["s"]
        if stop.startswith("B+"):
            if b is None or ev["atr3"] is None:
                return None
            mult = 0.5 if stop == "B+0.5ATR3" else 1.0
            px = round(b - s * max(1, math.ceil(round(ev["atr3"] * mult / TICK, 6))) * TICK, 3)
        elif stop == "origin+1":
            px = round(ev["level"] - s * TICK, 3)
        else:
            if ev["atr15"] is None:
                return None
            d = max(1, math.ceil(round(ev["atr15"] * (1 if stop == "1ATR15" else 2) / TICK, 6)))
            px = round(entry - s * d * TICK, 3)
        d = round(s * (entry - px) / TICK)
        return d if d >= 1 else None

    def run(self, s, i, entry, d, target_r, limit, market):
        risk = d * TICK
        stop, target = round(entry - s * risk, 3), round(entry + s * target_r * risk, 3)
        slip_in = TICK if market else 0
        if (s == 1 and self.L[i] <= stop) or (s == -1 and self.H[i] >= stop):
            return net(s, entry, stop, risk, slip_in, TICK), s * (stop - entry) / risk, i
        a, z = i + 1, min(len(self.T), i + 1 + (limit or HORIZON))
        if a >= z:
            return None
        lo, hi = self.L[a:z], self.H[a:z]
        sh = (lo <= stop) if s == 1 else (hi >= stop)
        th = (hi >= target) if s == 1 else (lo <= target)
        si = int(sh.argmax()) if sh.any() else None
        ti = int(th.argmax()) if th.any() else None
        if si is not None and (ti is None or si <= ti):
            j = a + si
            op = float(self.O[j])
            px = op if (s == 1 and op <= stop) or (s == -1 and op >= stop) else stop
            return net(s, entry, px, risk, slip_in, TICK), s * (px - entry) / risk, j
        if ti is not None:
            return net(s, entry, target, risk, slip_in, 0), float(target_r), a + ti
        j = z - 1
        px = float(self.X[j])
        return net(s, entry, px, risk, slip_in, TICK), s * (px - entry) / risk, j

    def table(self, sides=None):
        """(entry, stop, target, limit) -> arrays over events: r, gross, fill minute, exit minute, stop ticks. NaN where no trade."""
        n = len(self.events)
        out = {}
        for (kind, gap_min), stop in itertools.product(ENTRIES, STOPS):
            if kind == "market" and stop.startswith("B+"):
                continue
            base = [None] * n
            for k, ev in enumerate(self.events):
                f = self.fill(k, ev, kind, gap_min)
                if f is not None:
                    d = self.stop_distance(ev, stop, f[1], f[2])
                    if d is not None:
                        base[k] = (f[0], f[1], d)
            for target, limit in itertools.product(TARGETS, TIME_LIMITS):
                r, g, fi, xi, st = np.full(n, np.nan), np.full(n, np.nan), np.full(n, -1, dtype=np.int64), np.full(n, -1, dtype=np.int64), np.zeros(n)
                for k, b in enumerate(base):
                    if b is None:
                        continue
                    s = int(sides[k]) if sides is not None else self.events[k]["s"]
                    res = self.run(s, b[0], b[1], b[2], target, limit, kind == "market")
                    if res is not None:
                        r[k], g[k], xi[k] = res
                        fi[k], st[k] = b[0], b[2]
                out[(kind, gap_min, stop, target, limit)] = (r, g, fi, xi, st)
        return out


def event_masks(events):
    label = np.array([e["label"] for e in events])
    first = np.array([e["first"] for e in events])
    strength = np.array([e["strength"] for e in events])
    trig = {"first CHoCH": first, "all CHoCH": label == "CHoCH", "CHoCH+MSS": (label == "CHoCH") | (label == "MSS"), "MSS": label == "MSS", "BOS": label == "BOS"}
    stren = {x: strength >= x for x in STRENGTHS}
    return trig, stren, np.array([e["trend"] for e in events])


def greedy(order, fi, xi):
    keep, free = [], -1
    for k in order:
        if fi[k] >= free:
            keep.append(k)
            free = xi[k] + 1
    return keep


def search(sim, sides=None):
    events = sim.events
    trig, stren, trend = event_masks(events)
    s = sides if sides is not None else np.array([e["s"] for e in events])
    table = sim.table(sides)
    ist = ((sim.T // 60000 + 330) % 1440).astype(np.int32)
    dev_line = int(np.searchsorted(sim.T, SPLIT))
    rows = []
    for key, (r, g, fi, xi, st) in table.items():
        have = ~np.isnan(r)
        if have.sum() < MIN_DEV_TRADES:
            continue
        fill_min = np.where(fi >= 0, ist[np.clip(fi, 0, None)], -1)
        order_all = np.argsort(fi, kind="stable")
        for (tn, tm), (sn, (a, z)), (sv, sm), tr, ms in itertools.product(trig.items(), SESSIONS.items(), stren.items(), TRENDS, MIN_STOPS):
            mask = have & tm & sm & (fill_min >= a) & (fill_min < z)
            if tr:
                mask = mask & (s * trend == tr)
            if ms:
                mask = mask & (st >= ms)
            is_dev = fi < dev_line
            if (mask & is_dev).sum() < MIN_DEV_TRADES or r[mask & is_dev].sum() <= 0:
                continue
            keep = np.array(greedy(order_all[mask[order_all]].tolist(), fi, xi))
            dev = keep[is_dev[keep]]
            hold = keep[~is_dev[keep]]
            if len(dev) < MIN_DEV_TRADES:
                continue
            v = r[dev]
            total = float(v.sum())
            if total <= 0:
                continue
            sd = float(v.std(ddof=1))
            t = total / len(v) / sd * math.sqrt(len(v)) if sd else 0.0
            rows.append({"trigger": tn, "entry": key[0], "gap": key[1], "stop": key[2], "target": key[3], "limit_min": key[4], "session": sn, "strength": sv, "trend": tr, "min_stop": ms, "dev_n": len(dev), "dev_r": round(total, 1), "dev_won": round(100 * float((v > 0).mean()), 1), "dev_t": round(t, 2),
                         "hold_n": len(hold), "hold_r": round(float(r[hold].sum()), 1), "hold_won": round(100 * float((r[hold] > 0).mean()), 1) if len(hold) else None, "hold_gross": round(float(g[hold].sum()), 1)})
    return rows


def digest(rows):
    if not rows:
        return {"dev_positive": 0}
    rows = sorted(rows, key=lambda x: -x["dev_t"])
    top = rows[:20]
    tested = [x for x in rows if x["hold_n"] >= 10]
    strong = [x for x in tested if x["dev_t"] >= 2]
    return {"dev_positive": len(rows), "best_dev_t": rows[0]["dev_t"], "best_dev_r": rows[0]["dev_r"], "best_hold_r": rows[0]["hold_r"], "best_hold_n": rows[0]["hold_n"], "top20_median_hold_r": float(np.median([x["hold_r"] for x in top])), "top20_hold_positive": sum(x["hold_r"] > 0 for x in top),
            "strong_count": len(strong), "strong_hold_positive_pct": round(100 * sum(x["hold_r"] > 0 for x in strong) / len(strong), 1) if strong else None, "strong_median_hold_r": float(np.median([x["hold_r"] for x in strong])) if strong else None, "positive_both_ten_plus": sum(x["hold_r"] > 0 for x in tested)}


def main():
    guard.start()
    seeds = int(sys.argv[1]) if len(sys.argv) > 1 else 0
    data = load_cache()
    out = HERE.parent / "results" / "explore_combos.json"
    cache_id = f"{int(data[0][-1])}/{len(data[6])}"
    print("events", len(data[6]), "minutes", len(data[0]), f"loaded, peak {guard.peak_mb():.0f} MB, free {guard.free_gb():.1f} GB", flush=True)
    sim = Sim(data)
    result = json.loads(out.read_text(encoding="utf-8")) if out.exists() else None
    if result is None or result.get("cache_id") != cache_id:
        t0 = time.time()
        rows = search(sim)
        print("real search", round(time.time() - t0), "s, combos positive on Apr-Jul", len(rows), f"peak {guard.peak_mb():.0f} MB, free {guard.free_gb():.1f} GB", flush=True)
        result = {"built_utc": datetime.now(UTC).isoformat(), "cache_id": cache_id, "note": "Exploration on seen data. Chosen on Apr-Jul, checked on Aug-Nov.", "grid": {"triggers": TRIGGERS, "entries": ENTRIES, "stops": STOPS, "targets": TARGETS, "time_limits": TIME_LIMITS, "sessions": list(SESSIONS), "strengths": STRENGTHS, "trends": TRENDS, "min_stops": MIN_STOPS},
                  "real": digest(rows), "top": sorted(rows, key=lambda x: -x["dev_t"])[:50], "random": []}
        del rows
        print(result["real"], flush=True)
        for x in result["top"][:12]:
            print(x, flush=True)
        out.write_text(json.dumps(result, indent=1), encoding="utf-8", newline="\n")
    else:
        print("carrying on:", len(result["random"]), "random runs already saved", flush=True)
    n = len(sim.events)
    for seed in range(len(result["random"]), seeds):
        t1 = time.time()
        sides = np.random.default_rng(seed).choice([-1, 1], size=n)
        d = digest(search(sim, sides))
        result["random"].append(d)
        print("random", seed, round(time.time() - t1), "s", d, f"peak {guard.peak_mb():.0f} MB, free {guard.free_gb():.1f} GB", flush=True)
        out.write_text(json.dumps(result, indent=1), encoding="utf-8", newline="\n")
    print("SEARCH DONE", f"peak {guard.peak_mb():.0f} MB", flush=True)


if __name__ == "__main__":
    main()
