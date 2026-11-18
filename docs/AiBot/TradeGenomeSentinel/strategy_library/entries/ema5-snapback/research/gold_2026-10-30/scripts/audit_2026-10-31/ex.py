import sys, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from cand import *
m3 = v.live_m3(["2026-10-29", "2026-10-30"]); em = bt.ema(m3)
h = lambda q: (m3[q][0] + bt.IST).strftime("%d %H:%M")
for s in cand(m3, em):
    if "30 05:50" <= h(s["c5"]) <= "30 06:40" or "30 14:00" <= h(s["c5"]) <= "30 14:50":
        print("S" if s["short"] else "L", "C5", h(s["c5"]), "run", s["run"], "turns", s["turns"], "entry", s["entry"])
for q in range(len(m3)):
    if "30 06:03" <= h(q) <= "30 06:27" or "30 14:12" <= h(q) <= "30 14:39":
        b = m3[q][1]; print(h(q), b.open, b.close, f"d{b.close-em[q]:+.2f}")
