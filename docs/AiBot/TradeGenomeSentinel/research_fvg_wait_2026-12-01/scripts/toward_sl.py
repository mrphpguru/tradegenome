"""Owner 1 Dec: 'what if it moves towards the SL?' For every fill: how fast price came into the limit, and does an exit
on a 3M close beyond the FVG's far edge (within the first 1-3 3M candles after the fill) beat holding to the SL?"""
import json
import sys
from datetime import datetime
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parent))
import wait_study as W  # noqa: E402  (re-uses minutes() and the live engine; its module code rebuilds fills.json too)

FEE = {"cl": (0.000118, 0.01), "natgas": (0.000118, 0.001)}
out = []
for key in ("cl", "natgas"):
    eng = W.ngfvg.for_market(key)
    mins = W.minutes(key)
    rows, marks, b3, b15 = eng.structure(mins)
    sigs, times = eng.signals(rows, marks, b3, b15, 0)
    book = eng.book(rows, times, sigs, session=W.ngfvg.ALL_DAY, exclusive=False)
    idx = {int(r[0]): i for i, r in enumerate(rows)}
    fee, slip = FEE[key]
    for x in book:
        if x["stage"] != "closed" or not x.get("fill_ms"):
            continue
        s, e, st = x["s"], float(x["entry"]), float(x["stop"])
        far = float(x["low"]) if s == 1 else float(x["high"])  # the FVG edge on the SL side
        risk = abs(e - st)
        i1 = idx.get(int(x["fill_ms"]))
        if i1 is None:
            continue
        before = float(rows[max(i1 - 15, 0)][4])
        approach = (before - e) * s / risk  # how far price fell into the limit in the 15 min before the fill (R)
        r_hold = float(x["r_exact"]) if "r_exact" in x else None
        exits = {}
        for n in (1, 2, 3):
            # walk 1M from the fill; at each 3M close (minute ms % 3min == 2min) within n 3M candles, check close beyond far edge
            res = None
            first3 = (int(x["fill_ms"]) // 180000) * 180000
            for i in range(i1, len(rows)):
                t, h, l, c = int(rows[i][0]), float(rows[i][2]), float(rows[i][3]), float(rows[i][4])
                if (l <= st) if s == 1 else (h >= st):
                    break  # SL first: same as holding
                if (h >= float(x["target"])) if s == 1 else (l <= float(x["target"])):
                    break  # target first: same as holding
                if (t - first3) // 180000 >= n:
                    break
                if t % 180000 == 120000 and (c - far) * s < 0:
                    g = (c - e) * s
                    res = (g - fee * (e + c) - 2 * slip) / risk
                    break
            exits[n] = res
        out.append({"market": key, "half": "A" if int(x["fill_ms"]) < W.datetime(2026, 8, 1, tzinfo=W.IST).timestamp() * 1000 else "B",
                    "approach_r": round(approach, 2), "r_hold": r_hold, "early": exits, "wait_min": (int(x["fill_ms"]) - int(x["ready"])) // 60000})
(W.OUT / "toward_sl.json").write_text(json.dumps(out))
print("fills", len(out), "with r_hold", sum(1 for o in out if o["r_hold"] is not None))
