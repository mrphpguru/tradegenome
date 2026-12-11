"""Owner 11 Dec: break-even that still nets a little after fees + slippage, and what break-even costs in lost winners.
Rule 0.1 (entries unchanged), gold 19 Feb - 10 Nov. Management only: none / plain BE (stop at entry) / BE+ (stop locks
+0.1R or +0.25R after fees and slippage), all moved when price first reaches +1R."""
import json
from pathlib import Path
from engine2 import Cfg2, Sess, trade
from grid import data
from load import COSTS

FEE, SLIP, BUF = COSTS["xau"]


def manage(s, t, lock):
    b, side, e, risk, k = s.b, t["side"], t["entry"], t["risk"], t["fill_i"]
    sg = 1 if side == "buy" else -1
    sl, tp = e - sg * risk, e + sg * 3 * risk
    if lock is not None:
        lock_px = e + sg * (SLIP + 2 * FEE * e + lock * risk)
    be, px, why = False, None, None
    if (sg > 0 and b[k][3] <= sl) or (sg < 0 and b[k][2] >= sl):
        px, why = sl - sg * SLIP, "sl"
    m = k + 1
    while px is None and m < len(b):
        o, h, l = b[m][1], b[m][2], b[m][3]
        if b[m][0] >= s.t_exit[24]:
            px, why = o - sg * SLIP, "time"; break
        st = lock_px if be else sl
        if (sg > 0 and l <= st) or (sg < 0 and h >= st):
            px, why = (min(o, st) if sg > 0 else max(o, st)) - sg * SLIP, "be" if be else "sl"; break
        if (sg > 0 and h >= tp) or (sg < 0 and l <= tp):
            px, why = tp, "tp"; break
        if lock is not None and ((sg > 0 and h >= e + risk) or (sg < 0 and l <= e - risk)):
            be = True
        m += 1
    if px is None:
        px, why = b[-1][4] - sg * SLIP, "time"
    return (sg * (px - e) - FEE * (e + px)) / risk, why


ss, ema = data("xau", "2026-02-19", "2026-11-11")
trades = [(s, t) for s in ss if (t := trade(s, Cfg2(), FEE, SLIP, BUF))]
out = {}
for name, lock in (("no BE", None), ("plain BE (stop at entry)", 0.0), ("BE+ locks +0.1R net", 0.1), ("BE+ locks +0.25R net", 0.25)):
    res = [manage(s, t, lock) for s, t in trades]
    rs = [r for r, _ in res]
    W, L = sum(r for r in rs if r > 0), -sum(r for r in rs if r < 0)
    dev = sum(r for (s, t), (r, _) in zip(trades, res) if t["day"] < "2026-06-24")
    row = {"trades": len(rs), "won_pct": round(100 * sum(r > 0 for r in rs) / len(rs), 1), "net_r": round(sum(rs), 2),
           "pf": round(W / L, 2), "dev_net": round(dev, 2), "later_net": round(sum(rs) - dev, 2),
           "exits": {w: sum(x == w for _, x in res) for w in ("tp", "sl", "be", "time")}}
    if lock is not None:
        nobe = [manage(s, t, None) for s, t in trades]
        hit = [(a, n) for (a, n) in zip(res, nobe) if a[1] == "be"]
        row["be_exits"] = len(hit)
        row["be_avg_r"] = round(sum(a[0] for a, _ in hit) / len(hit), 3) if hit else None
        row["lost_winners"] = sum(n[1] == "tp" for _, n in hit)
        row["lost_winners_r"] = round(sum(n[0] - a[0] for a, n in hit if n[1] == "tp"), 2)
        row["saved_losers"] = sum(n[1] == "sl" for _, n in hit)
        row["saved_r"] = round(sum(a[0] - n[0] for a, n in hit if n[0] < a[0]), 2)
        row["net_effect_r"] = round(sum(a[0] - n[0] for a, n in hit), 2)
    out[name] = row
    print(name, json.dumps(row))
(Path(__file__).resolve().parents[1] / "results" / "be_cost.json").write_text(json.dumps(out, indent=1))
