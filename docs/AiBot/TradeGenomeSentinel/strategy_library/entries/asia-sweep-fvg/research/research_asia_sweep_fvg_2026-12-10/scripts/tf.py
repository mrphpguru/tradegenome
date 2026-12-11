"""PREREGISTRATION_10: frozen rules on 5M / 15M candles. python tf.py -> results/tf_<market>.json"""
from __future__ import annotations

import json
from dataclasses import replace
from datetime import date, timedelta
from pathlib import Path

from engine2 import Sess, ema200_15m
from grid import control, run, stats
from load import COSTS
from load_long import minutes
from long import RULES

TFS = (3, 5, 15)  # 3M added on the owner's request after 5M/15M were read: reported, labelled exploratory
OUT = Path(__file__).resolve().parents[1] / "results"


def group(bars, tf):
    out, cur = [], None
    for t, o, h, l, c in bars:
        k = t // (tf * 60_000)
        if cur is None or cur[0] != k:
            cur = [k, o, h, l, c]
            out.append(cur)
        else:
            cur[2], cur[3], cur[4] = max(cur[2], h), min(cur[3], l), c
    return [(k * tf * 60_000, o, h, l, c) for k, o, h, l, c in out]


def sessions(bars, tf):
    d, ss = date.fromtimestamp(bars[0][0] / 1000), []
    while d <= date(2026, 12, 10):
        if d.weekday() in (6, 0, 1, 2, 3):
            s = Sess(bars, d, tf)
            if s.w0 < s.w1[24]:
                ss.append(s)
        d += timedelta(1)
    return ss


def detail(m, ts):
    fee = COSTS[m][0]
    pts = [(1 if t["side"] == "buy" else -1) * (t["exit"] - t["entry"]) - fee * (t["entry"] + t["exit"]) for t in ts]
    w, l = [p for p in pts if p > 0], [p for p in pts if p <= 0]
    cost_r = sum(fee * (t["entry"] + t["exit"]) / t["risk"] for t in ts)
    return {"win_pct": round(100 * len(w) / len(ts), 1) if ts else 0, "avg_win_pt": round(sum(w) / len(w), 3) if w else 0,
            "avg_loss_pt": round(sum(l) / len(l), 3) if l else 0, "avg_stop_pt": round(sum(t["risk"] for t in ts) / len(ts), 3) if ts else 0,
            "total_pt": round(sum(pts), 2), "fees_r": round(cost_r, 1)}


def main(markets=("xau", "xag")):
    res = {}
    for m in markets:
        one = minutes(m)
        res[m] = {}
        for tf in ((1,) + TFS if m in ("cl", "natgas") else TFS):
            bars = group(one, tf)
            ss, ema = sessions(bars, tf), ema200_15m(bars)
            mid = ss[len(ss) // 2].d.isoformat()
            for name, c0 in RULES.items():
                c = replace(c0, wait=5 * tf)
                ts = run(m, ss, ema, c)
                s = stats(ts, mid) | {"beats": control(m, ss, ts, c) if ts else None} | detail(m, ts)
                res[m][f"{name} {tf}M"] = s
                print(m, name, tf, json.dumps(s))
    if "xau" not in res:
        for m in res:
            (OUT / f"tf_{m}.json").write_text(json.dumps(res[m], indent=1), encoding="utf-8")
        return
    for k, g in res["xau"].items():
        g["holds"] = bool(g["n"] >= 30 and g["net"] > 0 and g["pf"] >= 1.2 and (g["beats"] or 0) >= 90 and g["h1"] > 0
                          and g["h2"] > 0 and res["xag"][k]["net"] > 0)
    for m in res:
        (OUT / f"tf_{m}.json").write_text(json.dumps(res[m], indent=1), encoding="utf-8")


if __name__ == "__main__":
    import sys
    main(tuple(sys.argv[1:]) or ("xau", "xag"))
