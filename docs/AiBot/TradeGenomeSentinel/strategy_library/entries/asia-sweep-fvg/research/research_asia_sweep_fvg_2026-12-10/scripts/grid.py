"""PREREGISTRATION_3: python3 grid.py choose   -> results/grid_dev.json + candidates (gold development only)
                    python3 grid.py confirm  -> results/grid_confirm.json (one look: gold out-of-sample + silver)"""
from __future__ import annotations

import json
import random
import sys
from dataclasses import asdict, replace
from datetime import date, timedelta
from itertools import product
from pathlib import Path

from engine2 import Cfg2, Sess, ema200_15m, manage, trade
from load import COSTS, minutes

OUT = Path(__file__).resolve().parents[1] / "results"
SPACE = {"box": ["A", "B", "C"], "win": [24, 26], "swing": [2, 3], "fvg": ["leg", "shift"], "trend": [False, True],
         "entry": ["edge", "middle", "far"], "wait": [3, 5, 10], "min_x": [0.0, 3.0, 6.0], "rr": [2.0, 3.0, 4.0],
         "be": [True, False]}


def data(m, a, z):
    bars = minutes(m)
    d, ss = date.fromisoformat(a), []
    while d < date.fromisoformat(z):
        if d.weekday() in (6, 0, 1, 2, 3):
            ss.append(Sess(bars, d))
        d += timedelta(1)
    return ss, ema200_15m(bars)


def run(m, ss, ema, c):
    return [t for s in ss if (t := trade(s, c, *COSTS[m], ema=ema))]


def stats(ts, mid=None):
    rs = [t["r"] for t in ts]
    w, l = sum(r for r in rs if r > 0), -sum(r for r in rs if r < 0)
    o = {"n": len(rs), "net": round(sum(rs), 2), "pf": round(w / l, 2) if l else 99.0,
         "won": round(100 * sum(r > 0 for r in rs) / len(rs), 1) if rs else 0,
         "no_best3": round(sum(rs) - sum(sorted(rs)[-3:]), 2)}
    if mid:
        o["h1"] = round(sum(t["r"] for t in ts if t["day"] < mid), 2)
        o["h2"] = round(sum(t["r"] for t in ts if t["day"] >= mid), 2)
    return o


def control(m, ss, ts, c, runs=2000):
    by = {s.d.isoformat(): s for s in ss}
    fee, slip, _ = COSTS[m]
    both = [{sd: manage(by[t["day"]], sd, t["entry"], t["risk"], t["fill_i"], c, slip, fee, t.get("rr"))["r"] for sd in ("buy", "sell")} for t in ts]
    rng = random.Random(7)
    real = sum(t["r"] for t in ts)
    return round(100 * sum(sum(v[rng.choice(("buy", "sell"))] for v in both) < real for _ in range(runs)) / runs, 1)


def key(c):
    return tuple(getattr(c, k) for k in SPACE)


def choose():
    ss, ema = data("xau", "2026-02-19", "2026-06-24")
    mid = ss[len(ss) // 2].d.isoformat()
    cells = {}
    for vals in product(*SPACE.values()):
        c = Cfg2(**dict(zip(SPACE, vals)))
        cells[key(c)] = (c, stats(run("xau", ss, ema, c), mid))
    rows, cands = [], []
    for k, (c, s) in cells.items():
        nb = []
        for i, part in enumerate(SPACE):
            ch = SPACE[part]
            j = ch.index(k[i])
            for jj in (j - 1, j + 1):
                if 0 <= jj < len(ch):
                    nb.append(cells[k[:i] + (ch[jj],) + k[i + 1:]][1]["net"] > 0)
        s["nb_pos"] = round(sum(nb) / len(nb), 2)
        rows.append(asdict(c) | s)
        if s["n"] >= 40 and s["net"] > 0 and s["pf"] >= 1.3 and s["h1"] > 0 and s["h2"] > 0 and s["no_best3"] > 0 and s["nb_pos"] >= 0.7:
            cands.append((c, s))
    passed = []
    for c, s in sorted(cands, key=lambda x: -x[1]["net"]):
        s["beats"] = control("xau", ss, run("xau", ss, ema, c), c)
        if s["beats"] >= 90:
            passed.append(asdict(c) | s)
    fams, top = set(), []
    for p in passed:
        f = (p["box"], p["fvg"], p["trend"])
        if f not in fams and len(top) < 3:
            fams.add(f)
            top.append(p)
    pos = sum(r["net"] > 0 for r in rows)
    summary = {"cells": len(rows), "net_positive": pos, "pre_control_candidates": len(cands), "candidates": len(passed),
               "chosen": top, "by_part": {p: {str(v): round(sum(r["net"] for r in rows if r[p] == v) / sum(r[p] == v for r in rows), 2)
                                              for v in SPACE[p]} for p in SPACE}}
    OUT.mkdir(exist_ok=True)
    (OUT / "grid_dev.json").write_text(json.dumps({"summary": summary, "candidates": passed, "cells": rows}), encoding="utf-8")
    print(json.dumps(summary, indent=1))


def confirm():
    chosen = json.loads((OUT / "grid_dev.json").read_text())["summary"]["chosen"]
    g, ge = data("xau", "2026-06-24", "2026-11-11")
    s_, se = data("xag", "2026-02-19", "2026-11-11")
    out = []
    for p in chosen:
        c = Cfg2(**{k: p[k] for k in SPACE})
        gt, st = run("xau", g, ge, c), run("xag", s_, se, c)
        r = {"cell": {k: p[k] for k in SPACE}, "gold_oos": stats(gt) | {"beats": control("xau", g, gt, c)},
             "silver_all": stats(st) | {"beats": control("xag", s_, st, c)}}
        r["pass"] = r["gold_oos"]["net"] > 0 and r["gold_oos"]["pf"] >= 1.1 and r["silver_all"]["net"] > 0
        out.append(r)
    (OUT / "grid_confirm.json").write_text(json.dumps(out, indent=1), encoding="utf-8")
    print(json.dumps(out, indent=1))


if __name__ == "__main__":
    {"choose": choose, "confirm": confirm}[sys.argv[1]]()
