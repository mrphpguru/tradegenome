"""Step 2: London breakout of the Asia box (PREREGISTRATION_2.md). Usage: breakout.py <market> <period> [--unseal]
Writes results/bo_<market>_<period>.json and prints the summary."""
from __future__ import annotations

import itertools
import json
import random
import sys
from datetime import datetime, timedelta

import engine as E
import load
from run import pf, stats

BOXES = ("06:00", "07:00")
KS = ("K1", "K2", "K3")
STOPS = {"S1": 1.0, "S2": 1.5, "S3": 2.0}
XS = ("X1", "X2", "X3", "X4")
FS = ("F0", "F1", "F2")
PRIMARY = ("07:00", "K1", "S1", "X2", "F1")
SEEDS = 500
M1, M5 = E.M1, E.M5


def scan(mk, d, B, K, allow):
    L0, Bm = E.lon_wall(d, 0), E.lon_wall(d, E.BOX_ENDS[B])
    sig_end, k3_end = E.lon_wall(d, 600), E.lon_wall(d, 660)
    a, b = mk.idx(L0), mk.idx(Bm)
    if b - a < 0.8 * (Bm - L0) / M1:
        return {"skip": "box data hole"}
    hi, lo = max(mk.h[a:b]), min(mk.l[a:b])
    atr, _ = mk.at15(Bm)
    if not atr:
        return {"skip": "no ATR"}
    lvl = {1: hi + 0.1 * atr, -1: lo - 0.1 * atr}
    edge = {1: hi, -1: lo}
    base = {"hi": hi, "lo": lo, "atr": atr}
    trig = {1: False, -1: False}
    blocked = {1: False, -1: False}
    pending = None
    limit_side = None
    i = b
    while i < len(mk.t):
        t, o, h, l, c = mk.t[i], mk.o[i], mk.h[i], mk.l[i], mk.c[i]
        if pending is not None:
            if t > pending + 5 * M1:
                return {"skip": "data hole at entry"}
            s = pend_side
            return {"trade": dict(base, side=s, i=i, entry=o, limit=False, edge=edge[s])}
        if t >= k3_end or (t >= sig_end and limit_side is None):
            break
        if limit_side is not None:
            s = limit_side
            if (h >= lvl[1]) if s < 0 else (l <= lvl[-1]):
                return {"skip": "both broken"}
            if (l <= edge[s]) if s > 0 else (h >= edge[s]):
                px = min(edge[s], o) if s > 0 else max(edge[s], o)
                return {"trade": dict(base, side=s, i=i, entry=px, limit=True, edge=edge[s])}
            i += 1
            continue
        if t < sig_end:
            for s in (1, -1):
                if blocked[s]:
                    continue
                hit = (h >= lvl[s]) if s > 0 else (l <= lvl[s])
                if hit and not trig[s]:
                    trig[s] = True
                    if K == "K1":
                        if not allow(s, t, lvl[s]):
                            blocked[s] = True; continue
                        px = max(lvl[s], o) if s > 0 else min(lvl[s], o)
                        return {"trade": dict(base, side=s, i=i, entry=px, limit=False, edge=edge[s], stop_entry=True)}
                    if K == "K3":
                        if not allow(s, t, lvl[s]):
                            blocked[s] = True; continue
                        limit_side = s
                        break
            if K == "K2" and (t + M1) % M5 == 0:
                c5 = mk.c5.get(t + M1 - M5)
                for s in (1, -1):
                    if blocked[s]:
                        continue
                    if (c5[3] >= lvl[s]) if s > 0 else (c5[3] <= lvl[s]):
                        if not allow(s, t + M1, c5[3]):
                            blocked[s] = True; continue
                        pending, pend_side = t, s
                        break
        i += 1
    return {"skip": "no break" if not any(trig.values()) else "broken, no entry"}


def sim(mk, tr, side, stop_d, tp_d, t_exit):
    """Entry tr['entry'] at bar tr['i']; side may be mirrored. stop_d / tp_d = distances (tp_d None = no target)."""
    Ep, i = tr["entry"], tr["i"]
    stop = Ep - side * stop_d
    tp = None if tp_d is None else Ep + side * tp_d
    slip = mk.slip
    cost = mk.fee * Ep + (0 if tr["limit"] else slip)
    j = i
    while j < len(mk.t):
        t, o, h, l, c = mk.t[j], mk.o[j], mk.h[j], mk.l[j], mk.c[j]
        if t >= t_exit:
            px = o; cost += mk.fee * px + slip; break
        if (l <= stop) if side > 0 else (h >= stop):
            px = o if (j > i and ((o < stop) if side > 0 else (o > stop))) else stop
            cost += mk.fee * px + slip; break
        if tp is not None:
            reached = ((c >= tp) if side > 0 else (c <= tp)) if j == i else ((h >= tp) if side > 0 else (l <= tp))
            if reached:
                px = tp; cost += mk.fee * px; break
        j += 1
    else:
        return None
    gross = (px - Ep) * side
    return {"r": (gross - cost) / stop_d, "gross_r": gross / stop_d, "cost_r": cost / stop_d, "hold_min": (t - mk.t[i]) / M1}


def main():
    market, period = sys.argv[1], sys.argv[2]
    frm, trade_from, to = load.window(market, period)
    fee, slip, tick = load.costs(market)
    mk = E.Market(load.minutes(market, frm, to), fee, slip, tick)
    last = mk.t[-1]
    d0 = datetime.fromtimestamp(trade_from / 1000, E.LON).date()
    if market != "xau" or period != "development":
        d0 += timedelta(days=3) if market != "xau" else timedelta(days=0)
    days, d = [], d0
    while E.lon_wall(d, 16 * 60) < min(to, last):
        if d.weekday() < 5:
            days.append(d)
        d += timedelta(days=1)
    alld = sorted({datetime.fromtimestamp(t / 1000, E.LON).date() for t in mk.t[::60]})
    dirs = E.day_close_dirs(mk, alld)
    prev = {}
    for dd in days:
        p = dd - timedelta(days=1)
        while p.weekday() >= 5:
            p -= timedelta(days=1)
        prev[dd] = dirs.get(p)
    split = days[len(days) // 2]

    def allow_fn(f, dd):
        if f == "F0":
            return lambda s, t, px: True
        if f == "F1":
            def a(s, t, px):
                _, ema = mk.at15(t)
                return ema is not None and ((px > ema) if s > 0 else (px < ema))
            return a
        return lambda s, t, px: prev.get(dd) == s

    variants, funnels = {}, {}
    for B, K, F in itertools.product(BOXES, KS, FS):
        fun = {"days": len(days)}
        trades = []
        for dd in days:
            r = scan(mk, dd, B, K, allow_fn(F, dd))
            if "skip" in r:
                fun[r["skip"]] = fun.get(r["skip"], 0) + 1
                continue
            r["trade"]["day"] = dd
            trades.append(r["trade"])
        fun["entered"] = len(trades)
        funnels[(B, K, F)] = fun
        te_of = {dd: E.lon_wall(dd, 960) for dd in days}
        for S, X in itertools.product(STOPS, XS):
            rows = []
            for tr in trades:
                s = tr["side"]
                stop_px = tr["edge"] - s * STOPS[S] * tr["atr"]
                R = (tr["entry"] - stop_px) * s
                if R <= 0 or R > 3 * tr["atr"]:
                    continue
                width = tr["hi"] - tr["lo"]
                tp_d = {"X1": 2 * R, "X2": 3 * R, "X3": (tr["edge"] + s * width - tr["entry"]) * s, "X4": None}[X]
                a_ = sim(mk, tr, s, R, tp_d, te_of[tr["day"]])
                b_ = sim(mk, tr, -s, R, tp_d, te_of[tr["day"]])
                if a_ is None or b_ is None:
                    continue
                rows.append({**a_, "r_opp": b_["r"], "day": tr["day"].isoformat(), "side": "buy" if s > 0 else "sell",
                             "half": 1 if tr["day"] < split else 2, "entry_ms": mk.t[tr["i"]], "entry": tr["entry"]})
            variants[(B, K, S, X, F)] = rows

    rng = random.Random(20261208)
    keys = list(variants)
    rp = {k: [] for k in keys}
    best = []
    for _ in range(SEEDS):
        m = 0.0
        for k in keys:
            rs = [x["r"] if rng.random() < 0.5 else x["r_opp"] for x in variants[k]]
            p = pf(rs) if len(rs) >= 10 else 0.0
            rp[k].append(p); m = max(m, p)
        best.append(m)
    p95 = lambda xs: sorted(xs)[int(0.95 * len(xs)) - 1]  # noqa: E731
    sel = p95(best)
    out = {"market": market, "period": period, "days": len(days), "from": days[0].isoformat(), "to": days[-1].isoformat(),
           "selection_bar_pf": round(sel, 3), "variants": [], "funnels": []}
    for k in keys:
        rows = variants[k]
        st = stats(rows)
        st.update({"box": k[0], "entry": k[1], "stop": k[2], "exit": k[3], "filter": k[4],
                   "rand_p95_pf": round(p95(rp[k]), 3) if rows else None,
                   "h1_r": round(sum(x["r"] for x in rows if x["half"] == 1), 2),
                   "h2_r": round(sum(x["r"] for x in rows if x["half"] == 2), 2),
                   "opp_r": round(sum(x["r_opp"] for x in rows), 2),
                   "buy": stats([x for x in rows if x["side"] == "buy"]), "sell": stats([x for x in rows if x["side"] == "sell"])})
        out["variants"].append(st)
    for k, f in funnels.items():
        out["funnels"].append({"box": k[0], "entry": k[1], "filter": k[2], **f})
    out["trades"] = {"|".join(k): variants[k] for k in keys}
    (load.STUDY / "results" / f"bo_{market}_{period}.json").write_text(json.dumps(out, default=str))
    prim = next(v for v in out["variants"] if (v["box"], v["entry"], v["stop"], v["exit"], v["filter"]) == PRIMARY)
    V = sorted([v for v in out["variants"] if v["trades"] >= 20], key=lambda v: -v["pf"])
    print(f"{market} {period}: {len(days)} days {out['from']}..{out['to']} | selection bar PF {sel:.2f} | "
          f"variants with >=20 trades {len(V)}, positive {sum(v['total_r'] > 0 for v in V)}")
    for v in [prim] + V[:12]:
        if v["trades"]:
            print(f"  {v['box']} {v['entry']} {v['stop']} {v['exit']} {v['filter']} n={v['trades']} win={v['win_pct']} PF={v['pf']:.2f} "
                  f"R={v['total_r']:+.1f} h={v['h1_r']:+.1f}/{v['h2_r']:+.1f} woB3={v['net_wo_best3']:+.1f} rand95={v['rand_p95_pf']} "
                  f"opp={v['opp_r']:+.1f} cost%={v['cost_pct_gross']}")


if __name__ == "__main__":
    main()
