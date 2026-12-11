"""PREREGISTRATION_5: python3 grid5.py choose | confirm"""
import json
import sys
from dataclasses import asdict
from itertools import product
from pathlib import Path

from engine2 import Cfg2
from grid import control, data, run, stats

OUT = Path(__file__).resolve().parents[1] / "results"
SPACE = {"box": ["A", "D"], "reclaim": [False, True], "tp": ["rr", "box"], "entry": ["edge", "middle"],
         "be_mode": ["entry", "lock", "none"], "swing": [1, 2]}


def cfg(v):
    be = {"entry": (True, None), "lock": (True, 0.1), "none": (False, None)}[v["be_mode"]]
    return Cfg2(box=v["box"], reclaim=v["reclaim"], tp=v["tp"], entry=v["entry"], be=be[0], be_lock=be[1], swing=v["swing"])


def choose():
    ss, ema = data("xau", "2026-02-19", "2026-06-24")
    mid = ss[len(ss) // 2].d.isoformat()
    cells = {}
    for vals in product(*SPACE.values()):
        v = dict(zip(SPACE, vals))
        cells[vals] = (v, stats(run("xau", ss, ema, cfg(v)), mid))
    rows, cands = [], []
    for k, (v, s) in cells.items():
        nb = []
        for i, part in enumerate(SPACE):
            ch = SPACE[part]
            for alt in ch:
                if alt != k[i]:
                    nb.append(cells[k[:i] + (alt,) + k[i + 1:]][1]["net"] > 0)
        s["nb_pos"] = round(sum(nb) / len(nb), 2)
        rows.append(v | s)
        if s["n"] >= 40 and s["net"] > 0 and s["pf"] >= 1.3 and s["h1"] > 0 and s["h2"] > 0 and s["no_best3"] > 0 and s["nb_pos"] >= 0.7:
            cands.append((v, s))
    passed = []
    for v, s in sorted(cands, key=lambda x: -x[1]["net"]):
        c = cfg(v)
        s["beats"] = control("xau", ss, run("xau", ss, ema, c), c)
        if s["beats"] >= 90:
            passed.append(v | s)
    fams, top = set(), []
    for p in passed:
        f = (p["box"], p["reclaim"], p["tp"])
        if f not in fams and len(top) < 3:
            fams.add(f)
            top.append(p)
    by = {p: {str(x): round(sum(r["net"] for r in rows if r[p] == x) / sum(r[p] == x for r in rows), 2) for x in SPACE[p]} for p in SPACE}
    summ = {"cells": len(rows), "net_positive": sum(r["net"] > 0 for r in rows), "candidates": len(passed), "chosen": top, "by_part": by}
    (OUT / "grid5_dev.json").write_text(json.dumps({"summary": summ, "cells": rows}, indent=1))
    print(json.dumps(summ, indent=1))


def confirm():
    top = json.loads((OUT / "grid5_dev.json").read_text())["summary"]["chosen"]
    g, ge = data("xau", "2026-06-24", "2026-11-11")
    sv, se = data("xag", "2026-02-19", "2026-11-11")
    out = []
    for p in top:
        v = {k: p[k] for k in SPACE}
        c = cfg(v)
        gt, st = run("xau", g, ge, c), run("xag", sv, se, c)
        r = {"cell": v, "gold_oos": stats(gt) | {"beats": control("xau", g, gt, c)}, "silver": stats(st)}
        r["pass"] = r["gold_oos"]["net"] > 0 and r["gold_oos"]["pf"] >= 1.1 and r["silver"]["net"] > 0
        out.append(r)
        print(json.dumps(r))
    (OUT / "grid5_confirm.json").write_text(json.dumps(out, indent=1))


if __name__ == "__main__":
    {"choose": choose, "confirm": confirm}[sys.argv[1]]()
