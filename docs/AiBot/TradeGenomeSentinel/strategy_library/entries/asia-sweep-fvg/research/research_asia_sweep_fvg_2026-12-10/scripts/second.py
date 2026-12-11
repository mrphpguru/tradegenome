"""PREREGISTRATION_7: python3 second.py choose | confirm"""
import json
import sys
from dataclasses import replace
from itertools import product
from pathlib import Path

from engine2 import Cfg2, trade
from grid import data, stats, control
from load import COSTS

OUT = Path(__file__).resolve().parents[1] / "results"
SPACE = {"entry": ["edge", "middle"], "be_mode": ["lock", "none"], "sl_atr": [0.0, 0.25]}


def cfg(v):
    be = {"lock": (True, 0.1), "none": (False, None)}[v["be_mode"]]
    return Cfg2(entry=v["entry"], be=be[0], be_lock=be[1], sl_atr=v["sl_atr"])


def second(s, c, m):
    fee, slip, buf = COSTS[m]
    first = trade(s, Cfg2(), fee, slip, buf)
    if not first or first["why"] != "sl":
        return None
    side = first["side"]
    return trade(s, c, fee, slip, buf, gate=lambda sd, t: sd == side, start=first["exit_i"] + 1)


def run2(m, ss, c):
    return [t for s in ss if (t := second(s, c, m))]


def choose():
    ss, _ = data("xau", "2026-02-19", "2026-06-24")
    mid = ss[len(ss) // 2].d.isoformat()
    cells = {vals: stats(run2("xau", ss, cfg(dict(zip(SPACE, vals)))), mid) for vals in product(*SPACE.values())}
    rows, chosen = [], []
    for k, s in cells.items():
        nb = [cells[k[:i] + (a,) + k[i + 1:]]["net"] > 0 for i, p in enumerate(SPACE) for a in SPACE[p] if a != k[i]]
        s["nb_pos"] = round(sum(nb) / len(nb), 2)
        v = dict(zip(SPACE, k))
        c = cfg(v)
        s["beats"] = control("xau", ss, run2("xau", ss, c), c)
        rows.append(v | s)
        print(v, s)
    ok = [r for r in rows if r["n"] >= 25 and r["net"] > 0 and r["pf"] >= 1.3 and r["h1"] > 0 and r["h2"] > 0
          and r["no_best3"] > 0 and r["beats"] >= 90 and r["nb_pos"] >= 0.7]
    chosen = sorted(ok, key=lambda r: -r["net"])[:2]
    (OUT / "second_dev.json").write_text(json.dumps({"cells": rows, "chosen": chosen}, indent=1))
    print("chosen", chosen)


def confirm():
    for p in json.loads((OUT / "second_dev.json").read_text())["chosen"]:
        c = cfg({k: p[k] for k in SPACE})
        g, _ = data("xau", "2026-06-24", "2026-11-11")
        sv, _ = data("xag", "2026-02-19", "2026-11-11")
        print(p, "gold later", stats(run2("xau", g, c)), "silver", stats(run2("xag", sv, c)))


if __name__ == "__main__":
    {"choose": choose, "confirm": confirm}[sys.argv[1]]()
