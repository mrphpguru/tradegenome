"""Run the 162-variant grid on one market and period (PREREGISTRATION.md §1-5). Usage:
  run.py <market> <period>      e.g. run.py xau development
Writes results/<market>_<period>.json and prints the summary."""
from __future__ import annotations

import itertools
import json
import random
import sys
from datetime import date, datetime, timedelta, timezone

import engine as E
import load

SEEDS = 500


def pf(rs):
    gp = sum(r for r in rs if r > 0)
    gl = -sum(r for r in rs if r < 0)
    return gp / gl if gl > 0 else (99.0 if gp > 0 else 0.0)


def stats(rows):
    rs = [x["r"] for x in rows]
    if not rs:
        return {"trades": 0}
    eq = peak = dd = 0.0
    streak = worst = 0
    for r in rs:
        eq += r; peak = max(peak, eq); dd = max(dd, peak - eq)
        streak = streak + 1 if r < 0 else 0; worst = max(worst, streak)
    gross = sum(x["gross_r"] for x in rows)
    cost = sum(x["cost_r"] for x in rows)
    best3 = sorted(rs, reverse=True)[:3]
    return {"trades": len(rs), "win_pct": round(100 * sum(r > 0 for r in rs) / len(rs), 1), "pf": round(pf(rs), 3),
            "avg_r": round(sum(rs) / len(rs), 3), "total_r": round(sum(rs), 2), "dd_r": round(dd, 2),
            "streak": worst, "cost_pct_gross": round(100 * cost / sum(abs(x["gross_r"]) for x in rows), 1) if gross else None,
            "hold_min": round(sorted(x["hold_min"] for x in rows)[len(rs) // 2]),
            "net_wo_best3": round(sum(rs) - sum(best3), 2)}


def main():
    market, period = sys.argv[1], sys.argv[2]
    frm, trade_from, to = load.window(market, period)
    fee, slip, tick = load.costs(market)
    bars = load.minutes(market, frm, to)
    mk = E.Market(bars, fee, slip, tick)
    last = mk.t[-1]
    d0 = datetime.fromtimestamp(trade_from / 1000, E.LON).date()
    if market != "xau" or period != "development":
        d0 += timedelta(days=3)  # indicator warm-up inside the window
    days = []
    d = d0
    while E.lon_wall(d, 16 * 60) < min(to, last):
        if d.weekday() < 5:
            days.append(d)
        d += timedelta(days=1)
    alld = sorted({datetime.fromtimestamp(t / 1000, E.LON).date() for t in mk.t[:: 60]})
    dirs = E.day_close_dirs(mk, alld)
    prev_dir = {}
    for dd in days:
        p = dd - timedelta(days=1)
        while p.weekday() >= 5:
            p -= timedelta(days=1)
        prev_dir[dd] = dirs.get(p)
    half_split = days[len(days) // 2]

    def allow_fn(f, dd):
        if f == "F0":
            return lambda s, t, px: True
        if f == "F1":
            def a(s, t, px):
                _, ema = mk.at15(t)
                return ema is not None and ((px < ema) if s < 0 else (px > ema))
            return a
        return lambda s, t, px: prev_dir.get(dd) == s

    variants, funnels = {}, {}
    for B, En, F in itertools.product(E.BOX_ENDS, E.ENTRIES, E.FILTERS):
        fun = {"days": len(days)}
        trades = []
        for dd in days:
            res = E.scan(mk, dd, B, En, allow_fn(F, dd))
            if "skip" in res:
                fun[res["skip"]] = fun.get(res["skip"], 0) + 1
                continue
            tr = res["trade"]
            s = tr["side"]
            R = (tr["entry"] - (tr["X"] - s * 0.1 * tr["atr"])) * s
            if R < 0.2 * tr["atr"] or R > 2 * tr["atr"]:
                fun["skip: risk size"] = fun.get("skip: risk size", 0) + 1
                continue
            tr["edge_other"] = tr["lo"] if s < 0 else tr["hi"]
            tr["mid"] = (tr["hi"] + tr["lo"]) / 2
            if (tr["entry"] - tr["edge_other"]) * -s < R:
                fun["skip: target < 1R"] = fun.get("skip: target < 1R", 0) + 1
                continue
            fun["entered"] = fun.get("entered", 0) + 1
            tr["day"] = dd
            trades.append(tr)
        funnels[(B, En, F)] = fun
        for X, T in itertools.product(E.EXITS, E.TIME_EXITS):
            rows = []
            for tr in trades:
                te = E.lon_wall(tr["day"], E.TIME_EXITS[T])
                a = E.simulate(mk, tr, tr["side"], X, te)
                b = E.simulate(mk, tr, -tr["side"], X, te)
                if a is None or b is None:
                    continue
                rows.append({**a, "r_opp": b["r"], "day": tr["day"].isoformat(), "side": "sell" if tr["side"] < 0 else "buy",
                             "entry_ms": mk.t[tr["i"]], "entry": tr["entry"], "box_w_atr": (tr["hi"] - tr["lo"]) / tr["atr"],
                             "half": 1 if tr["day"] < half_split else 2, "wd": tr["day"].weekday()})
            variants[(B, En, X, T, F)] = rows

    # random control
    rng = random.Random(20261208)
    keys = list(variants)
    rand_pf = {k: [] for k in keys}
    best_per_seed = []
    for _ in range(SEEDS):
        best = 0.0
        for k in keys:
            rs = [x["r"] if rng.random() < 0.5 else x["r_opp"] for x in variants[k]]
            p = pf(rs) if len(rs) >= 10 else 0.0
            rand_pf[k].append(p); best = max(best, p)
        best_per_seed.append(best)
    p95 = lambda xs: sorted(xs)[int(0.95 * len(xs)) - 1] if xs else None  # noqa: E731
    sel_bar = p95(best_per_seed)

    out = {"market": market, "period": period, "days": len(days), "from": days[0].isoformat(), "to": days[-1].isoformat(),
           "half_split": half_split.isoformat(), "selection_bar_pf": round(sel_bar, 3), "variants": [], "funnels": []}
    for k in keys:
        rows = variants[k]
        st = stats(rows)
        st.update({"box": k[0], "entry": k[1], "exit": k[2], "time": k[3], "filter": k[4],
                   "rand_p95_pf": round(p95(rand_pf[k]), 3) if rows else None,
                   "h1_r": round(sum(x["r"] for x in rows if x["half"] == 1), 2),
                   "h2_r": round(sum(x["r"] for x in rows if x["half"] == 2), 2),
                   "sell": stats([x for x in rows if x["side"] == "sell"]),
                   "buy": stats([x for x in rows if x["side"] == "buy"])})
        out["variants"].append(st)
    for k, f in funnels.items():
        out["funnels"].append({"box": k[0], "entry": k[1], "filter": k[2], **f})
    out["trades"] = {"|".join(k): variants[k] for k in keys}
    path = load.STUDY / "results" / f"{market}_{period}.json"
    path.write_text(json.dumps(out, default=str))

    V = sorted(out["variants"], key=lambda v: -(v.get("pf") or 0))
    prim = next(v for v in out["variants"] if (v["box"], v["entry"], v["exit"], v["time"], v["filter"]) == E.PRIMARY)
    print(f"{market} {period}: {len(days)} days {out['from']} .. {out['to']}; selection-adjusted random bar PF {sel_bar:.2f}")
    hdr = "box   ent exit time  filt trades win%   PF   avgR  totR  h1    h2   woBest3 randP95 cost%"
    print(hdr)
    for v in [prim] + V[:15]:
        if not v["trades"]:
            continue
        print(f"{v['box']} {v['entry']} {v['exit']}  {v['time']} {v['filter']} {v['trades']:5} {v['win_pct']:5} {v['pf']:5.2f} "
              f"{v['avg_r']:6.3f} {v['total_r']:6.1f} {v['h1_r']:5.1f} {v['h2_r']:5.1f} {v['net_wo_best3']:6.1f} "
              f"{v['rand_p95_pf']:6.2f} {v['cost_pct_gross']}")
    pos = sum(1 for v in out["variants"] if v["trades"] and v["total_r"] > 0)
    print(f"variants net positive: {pos} of {len(out['variants'])}")
    for f in out["funnels"]:
        if f["filter"] == "F0":
            print("funnel", f)


if __name__ == "__main__":
    main()
