"""Step 3 (PREREGISTRATION_3.md): the one rule on gold validation. Runs only that rule."""
import json, random
from datetime import datetime, timedelta
import engine as E, load
from breakout import scan, sim
from run import pf, stats
frm, tf, to = load.window("xau", "validation"); fee, slip, tick = load.costs("xau")
mk = E.Market(load.minutes("xau", frm, to), fee, slip, tick)
d = datetime.fromtimestamp(tf / 1000, E.LON).date(); days = []
while E.lon_wall(d, 960) < min(to, mk.t[-1]):
    if d.weekday() < 5: days.append(d)
    d += timedelta(days=1)
def allow(s, t, px):
    _, ema = mk.at15(t); return ema is not None and ((px > ema) if s > 0 else (px < ema))
split = days[len(days) // 2]; rows = []; fun = {}
for dd in days:
    r = scan(mk, dd, "06:00", "K1", allow)
    if "skip" in r: fun[r["skip"]] = fun.get(r["skip"], 0) + 1; continue
    tr = r["trade"]; s = tr["side"]; R = (tr["entry"] - (tr["edge"] - s * 1.5 * tr["atr"])) * s
    if R <= 0 or R > 3 * tr["atr"]: fun["risk"] = fun.get("risk", 0) + 1; continue
    a = sim(mk, tr, s, R, None, E.lon_wall(dd, 960)); b = sim(mk, tr, -s, R, None, E.lon_wall(dd, 960))
    if a is None or b is None: continue
    rows.append({**a, "r_opp": b["r"], "day": dd.isoformat(), "side": "buy" if s > 0 else "sell", "half": 1 if dd < split else 2,
                 "entry_time": datetime.fromtimestamp(mk.t[tr["i"]] / 1000, E.LON).strftime("%H:%M"), "entry": tr["entry"], "R_px": R})
st = stats(rows)
rng = random.Random(20261208); rp = []; rt = []
for _ in range(500):
    rs = [x["r"] if rng.random() < .5 else x["r_opp"] for x in rows]; rp.append(pf(rs)); rt.append(sum(rs))
rp.sort(); rt.sort()
out = {"days": len(days), "from": days[0].isoformat(), "to": days[-1].isoformat(), "funnel": fun, "stats": st,
       "h1_r": round(sum(x["r"] for x in rows if x["half"] == 1), 2), "h2_r": round(sum(x["r"] for x in rows if x["half"] == 2), 2),
       "buy": stats([x for x in rows if x["side"] == "buy"]), "sell": stats([x for x in rows if x["side"] == "sell"]),
       "random_median_pf": round(rp[250], 3), "random_p95_pf": round(rp[474], 3), "random_median_r": round(rt[250], 2),
       "pct_vs_random_r": sum(t < st.get("total_r", 0) for t in rt) / 5, "usd_at_0_4_lot_risk_note": "R in price x 0.4 lot",
       "net_usd_04": round(sum(x["r"] * x["R_px"] for x in rows) * 0.4, 2), "trades": rows}
(load.STUDY / "results" / "step3_xau_validation.json").write_text(json.dumps(out, default=str))
print(json.dumps({k: v for k, v in out.items() if k != "trades"}, indent=1))
for x in rows: print(x["day"], x["side"], x["entry_time"], round(x["r"], 2))
