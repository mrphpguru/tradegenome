"""Descriptive only (after the confirm look failed): every grid cell on gold out-of-sample, rank agreement with development."""
import json
from itertools import product
from pathlib import Path
from engine2 import Cfg2
from grid import SPACE, data, run, stats, OUT
g, ge = data("xau", "2026-06-24", "2026-11-11")
dev = {tuple(r[k] for k in SPACE): r["net"] for r in json.loads((OUT / "grid_dev.json").read_text())["cells"]}
rows = []
for vals in product(*SPACE.values()):
    s = stats(run("xau", g, ge, Cfg2(**dict(zip(SPACE, vals)))))
    rows.append((dev[vals], s["net"], s["pf"], vals))
def rank(x):
    o = sorted(range(len(x)), key=lambda i: x[i]); r = [0] * len(x)
    for p, i in enumerate(o): r[i] = p
    return r
a, b = rank([r[0] for r in rows]), rank([r[1] for r in rows])
n = len(rows); rho = 1 - 6 * sum((x - y) ** 2 for x, y in zip(a, b)) / (n * (n * n - 1))
both = [r for r in rows if r[0] > 0 and r[1] > 0 and r[2] >= 1.2]
top = sorted(rows, key=lambda r: -r[1])[:5]
out = {"cells": n, "oos_positive": sum(r[1] > 0 for r in rows), "dev_and_oos_positive_pf12": len(both),
       "rank_corr_dev_vs_oos": round(rho, 3), "oos_best5": [dict(zip(SPACE, r[3])) | {"dev": r[0], "oos": r[1], "pf": r[2]} for r in top]}
(OUT / "grid_oos_descriptive.json").write_text(json.dumps(out, indent=1))
print(json.dumps(out, indent=1))
