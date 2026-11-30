"""Crude rule C1 (frozen 30 Nov 2026): every backtest trade, CoinDCX crude 1M, 1 Apr -> 27 Nov 2026."""
import csv
from datetime import datetime
import numpy as np
import wait as W
G = W.G
v3 = G.prior >= 0.75
busy, rows = -1, []
for k, s in enumerate(G.sts):
    if not v3[k] or s.emin <= busy:
        continue
    ent = W.confirm(k, "P", x=0.75)
    if ent is None or ent[0] <= busy:
        continue
    t = W.trade(k, ent, True, False)
    if t is None:
        continue
    net, xm, why, r2 = t
    busy = xm
    tgt = s.entry + s.side * 4 * G.risk[k]
    ts = lambda ms: datetime.fromtimestamp(ms / 1000, G.trail.IST).strftime("%Y-%m-%d %H:%M")
    rows.append({"no": len(rows) + 1, "side": "BUY" if s.side == 1 else "SELL", "entry_ist": ts(int(G.m.t[ent[0]])),
                 "entry": round(ent[1], 2), "stop": round(s.stop, 2), "target": round(tgt, 2),
                 "exit_ist": ts(int(G.m.t[xm])), "result": ["STOP", "TARGET", "-", "-", "OPEN AT END"][why],
                 "net_pts": round(net, 3), "risk_pts": round(r2, 3), "net_R": round(net / r2, 2)})
out = W.RESULTS / "crude_rule_c1_trades.csv"
with out.open("w", newline="") as fh:
    w = csv.DictWriter(fh, fieldnames=list(rows[0])); w.writeheader(); w.writerows(rows)
net = np.array([r["net_pts"] for r in rows]); eq = np.cumsum(net)
mo = {}
for r in rows:
    mo[r["entry_ist"][:7]] = round(mo.get(r["entry_ist"][:7], 0) + r["net_pts"], 2)
streak = worst = 0
for x in net:
    streak = streak + 1 if x <= 0 else 0; worst = max(worst, streak)
print(f"trades {len(rows)} | won {int((net>0).sum())} ({100*(net>0).mean():.1f}%) | PF {G.pf(net):.2f} | net {net.sum():+.2f} pts | "
      f"avg win {net[net>0].mean():+.3f} avg loss {net[net<=0].mean():+.3f} | worst DD {float((eq-np.maximum.accumulate(np.r_[0,eq])[1:]).min()):.2f} | "
      f"worst losing run {worst} | avg risk {np.mean([r['risk_pts'] for r in rows]):.3f} pts")
print("months:", mo)
print("first 3:", rows[:3]); print("last 3:", rows[-3:])
