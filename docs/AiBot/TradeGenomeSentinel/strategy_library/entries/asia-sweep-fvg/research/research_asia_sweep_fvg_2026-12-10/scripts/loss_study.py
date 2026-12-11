"""Owner 11 Dec: study every losing trade minute by minute (rule 0.1 entries, gold 19 Feb - 10 Nov).
Path facts per trade (fixed SL, no BE, to 04:00 NY), loser types, and winner-vs-loser cohorts on 12 facts, each split at
the development median and read in development AND the later months (a fact counts only if it points the same way in both)."""
import json
from pathlib import Path
from statistics import median

from engine2 import Cfg2, trade
from grid import data
from load import COSTS, NY
from datetime import datetime

F, S, B = COSTS["xau"]
CUT = "2026-06-24"
ss, ema = data("xau", "2026-02-19", "2026-11-11")


def atr15(s, k):
    """ATR of the last 14 completed 15-minute buckets before bar k (true range on 15M aggregates)."""
    b = s.b
    buckets, cur = [], None
    for x in b[:k]:
        q = x[0] // 900_000
        if cur is None or cur[0] != q:
            cur = [q, x[1], x[2], x[3], x[4]]
            buckets.append(cur)
        else:
            cur[2], cur[3], cur[4] = max(cur[2], x[2]), min(cur[3], x[3]), x[4]
    bs = buckets[:-1][-15:]
    trs = [max(h - l, abs(h - pc[4]), abs(l - pc[4])) for pc, (_, _, h, l, _) in zip(bs, bs[1:])]
    return sum(trs) / len(trs) if trs else None


rows = []
for s in ss:
    t = trade(s, Cfg2(), F, S, B)
    if not t:
        continue
    b, k, sg = s.b, t["fill_i"], (1 if t["side"] == "buy" else -1)
    e, risk = t["entry"], t["risk"]
    sl, tp = e - sg * risk, e + sg * 3 * risk
    mfe = mae = 0.0
    stop_i = None
    for m in range(k, len(b)):
        if b[m][0] >= s.t_exit[24]:
            break
        fav = (b[m][2] - e) / risk if sg > 0 else (e - b[m][3]) / risk
        adv = (e - b[m][3]) / risk if sg > 0 else (b[m][2] - e) / risk
        if m > k:
            mfe = max(mfe, fav)
        mae = max(mae, adv)
        if (sg > 0 and b[m][3] <= sl) or (sg < 0 and b[m][2] >= sl):
            stop_i = m
            break
        if (sg > 0 and b[m][2] >= tp) or (sg < 0 and b[m][3] <= tp):
            break
    after_tp = after_1r = False
    if stop_i is not None:
        for m in range(stop_i + 1, len(b)):
            if b[m][0] >= s.t_exit[24]:
                break
            if (sg > 0 and b[m][2] >= e + risk) or (sg < 0 and b[m][3] <= e - risk):
                after_1r = True
            if (sg > 0 and b[m][2] >= tp) or (sg < 0 and b[m][3] <= tp):
                after_tp = True
                break
    hi, lo = s.box["A"]
    a15 = atr15(s, k)
    depth = (t["ext"] - hi) if sg < 0 else (lo - t["ext"])
    fill_t = datetime.fromtimestamp(b[k][0] / 1000, NY)
    rows.append({"day": t["day"], "side": t["side"], "r": round(t["r"], 2), "why": t["why"], "dev": t["day"] < CUT,
                 "mfe_r": round(mfe, 2), "mae_r": round(min(mae, 1.0), 2),
                 "min_to_stop": None if stop_i is None else (b[stop_i][0] - b[k][0]) // 60000,
                 "stopped_then_1r": after_1r, "stopped_then_tp": after_tp,
                 "f_box_pts": round(hi - lo, 2), "f_box_atr": round((hi - lo) / a15, 2) if a15 else None,
                 "f_risk_pts": round(risk, 2), "f_risk_atr": round(risk / a15, 2) if a15 else None,
                 "f_sweep_depth_pts": round(depth, 2), "f_sweep_depth_risk": round(depth / risk, 2),
                 "f_fvg_pts": round(t.get("ext", 0) and 0 or 0, 2),
                 "f_entry_inside_box": (e < hi) if sg < 0 else (e > lo),
                 "f_entry_hour": fill_t.hour + fill_t.minute / 60,
                 "f_wait_min": (b[k][0] - s.t_win) // 60000,
                 "f_atr15": round(a15, 2) if a15 else None})
# FVG size from the replay export logic (gap between candle 1 and 3): recompute quickly from engine setups
from engine2 import setups
for r, s in zip(rows, [s for s in ss if trade(s, Cfg2(), F, S, B)]):
    st = next(x for x in setups(s, r["side"], Cfg2()) if True)
    r.pop("f_fvg_pts")

L = [r for r in rows if r["r"] <= 0]
W = [r for r in rows if r["r"] > 0]
types = {
    "wrong from the start (never +0.3R)": [r for r in L if r["mfe_r"] < 0.3],
    "went +0.3 to +1R, then stop": [r for r in L if 0.3 <= r["mfe_r"] < 1 and r["why"] == "sl"],
    "reached +1R, then break-even": [r for r in L if r["why"] == "be"],
    "time exit at a loss": [r for r in L if r["why"] == "time"],
}
out = {"trades": len(rows), "losers": len(L), "winners": len(W),
       "loser_types": {k: {"n": len(v), "r": round(sum(x["r"] for x in v), 2),
                           "median_min_to_stop": median([x["min_to_stop"] for x in v if x["min_to_stop"] is not None] or [0]),
                           "then_hit_target_later": sum(x["stopped_then_tp"] for x in v)} for k, v in types.items()},
       "stopped_then_target": sum(r["stopped_then_tp"] for r in L), "stopped_then_1r": sum(r["stopped_then_1r"] for r in L),
       "median_mfe_losers": median(r["mfe_r"] for r in L), "median_mfe_winners": median(r["mfe_r"] for r in W)}
cohorts = []
feats = [f for f in rows[0] if f.startswith("f_")]
for f in feats:
    if isinstance(rows[0][f], bool):
        groups = {"yes": lambda r: r[f], "no": lambda r: not r[f]}
        cut = None
    else:
        vals = sorted(r[f] for r in rows if r["dev"] and r[f] is not None)
        cut = vals[len(vals) // 2]
        groups = {f"< {cut}": lambda r, c=cut: r[f] is not None and r[f] < c, f">= {cut}": lambda r, c=cut: r[f] is not None and r[f] >= c}
    for g, fn in groups.items():
        d = [r for r in rows if r["dev"] and fn(r)]
        o = [r for r in rows if not r["dev"] and fn(r)]
        cohorts.append({"fact": f[2:], "group": g, "dev_n": len(d), "dev_r": round(sum(r["r"] for r in d), 1),
                        "later_n": len(o), "later_r": round(sum(r["r"] for r in o), 1),
                        "won_pct": round(100 * sum(r["r"] > 0 for r in d + o) / max(1, len(d + o)))})
out["cohorts"] = cohorts
res = Path(__file__).resolve().parents[1] / "results"
(res / "loss_study.json").write_text(json.dumps({"summary": out, "trades": rows}, indent=1, default=str))
print(json.dumps({k: v for k, v in out.items() if k != "cohorts"}, indent=1))
for c in cohorts:
    flag = "BOTH+" if c["dev_r"] > 0 and c["later_r"] > 0 else ""
    print(f'{c["fact"]:20} {c["group"]:12} dev {c["dev_n"]:3} {c["dev_r"]:+6.1f} | later {c["later_n"]:3} {c["later_r"]:+6.1f} | won {c["won_pct"]}% {flag}')
