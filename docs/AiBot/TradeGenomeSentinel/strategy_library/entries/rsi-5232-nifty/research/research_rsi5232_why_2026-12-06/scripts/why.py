import sys, csv, json
from collections import defaultdict
from datetime import date
import pandas as pd
R, S = sys.argv[1], sys.argv[2]
sys.path.insert(0, R + "/scripts"); sys.argv = ["x", S + "/rsidata"]
import check_signals as CS
CH = max(json.load(open("/home/sunanda/sentinel/tradegenome/config/option_charges.json"))["versions"], key=lambda v: v["from"])
def chg(price, sell):
    t = price * 65; x = {"brokerage": CH["brokerage_per_order"], "exchange": CH["exchange_txn_pct"]/100*t, "stt": (CH["stt_sell_pct"] if sell else 0)/100*t,
         "sebi": CH["sebi_pct"]/100*t, "stamp": (0 if sell else CH["stamp_buy_pct"])/100*t}
    x["gst"] = CH["gst_pct"]/100*(x["brokerage"]+x["exchange"]+x["sebi"]); return sum(x.values())/65
SLIP = {"sold": 2.0, "hedge": 0.5}
T = {}
for r in csv.DictReader(open(R + "/results/backtest_d30.csv")):
    n = int(r["trade"]); t = T.setdefault(n, {"side": r["side"], "o": None, "c": None, "gross": 0, "cost": 0, "sold_gross": 0, "hedge_gross": 0, "prem": None, "k": None})
    o, c = date.fromisoformat(r["open_day"]), date.fromisoformat(r["close_day"])
    cost = 2*SLIP[r["role"]] + chg(float(r["open_px"]), r["role"] == "sold") + chg(float(r["close_px"]), r["role"] != "sold")
    t["gross"] += float(r["gross"]); t["cost"] += cost
    t["sold_gross" if r["role"] == "sold" else "hedge_gross"] += float(r["gross"])
    t["o"] = min(t["o"] or o, o); t["c"] = max(t["c"] or c, c)
    if r["role"] == "sold" and t["prem"] is None: t["prem"], t["k"] = float(r["open_px"]), float(r["k"])
h = CS.hourly(); h["rsi"] = CS.rsi(h.close)
d = h.close.groupby(h.index.date).last(); d.index = pd.to_datetime(d.index)
ret = d.pct_change()
P = {"2021–24": (date(2021, 9, 1), date(2024, 12, 31)), "2025–26": (date(2025, 1, 1), date(2026, 12, 31))}
def per(lo, hi):
    tr = [t for t in T.values() if lo <= t["o"] <= hi]
    hold = [(t["c"] - t["o"]).days for t in tr]
    net = [t["gross"] - t["cost"] for t in tr]
    q = [t for t, hd in zip(tr, hold) if hd <= 5]; l = [t for t, hd in zip(tr, hold) if hd > 5]
    yrs = (hi - lo).days / 365.25 if hi < date(2026, 12, 6) else (date(2026, 12, 4) - lo).days / 365.25
    dd = d[(d.index >= str(lo)) & (d.index <= str(hi))]; rr = ret[(ret.index >= str(lo)) & (ret.index <= str(hi))]
    rs = h.rsi[(h.index >= str(lo)) & (h.index <= str(hi) + " 23:59")]
    flips = sum(1 for t in tr) / yrs
    spot_at = {t["o"]: float(d[d.index <= str(t["o"])].iloc[-1]) for t in tr}
    dist = [abs(spot_at[t["o"]] - t["k"]) / spot_at[t["o"]] * 100 for t in tr]
    side = lambda s: (sum(1 for t in tr if t["side"] == s), round(sum(t["gross"] - t["cost"] for t in tr if t["side"] == s), 1))
    return {"trades": len(tr), "trades_per_year": round(len(tr) / yrs, 1), "net": round(sum(net), 1), "net_per_year": round(sum(net) / yrs, 1),
            "win_pct": round(100 * sum(x > 0 for x in net) / len(net), 1), "avg_hold_days": round(sum(hold) / len(hold), 1),
            "quick_flips_le5d": (len(q), round(sum(t["gross"] - t["cost"] for t in q), 1), round(100 * len(q) / len(tr))),
            "longer_gt5d": (len(l), round(sum(t["gross"] - t["cost"] for t in l), 1), round(100 * sum(t["gross"] - t["cost"] > 0 for t in l) / max(len(l), 1))),
            "sold_gross": round(sum(t["sold_gross"] for t in tr), 1), "hedge_gross": round(sum(t["hedge_gross"] for t in tr), 1), "costs": round(sum(t["cost"] for t in tr), 1),
            "cost_per_trade": round(sum(t["cost"] for t in tr) / len(tr), 2), "PE": side("PE"), "CE": side("CE"),
            "avg_sold_premium": round(sum(t["prem"] for t in tr) / len(tr), 1), "avg_strike_distance_pct": round(sum(dist) / len(dist), 2),
            "nifty_change_pct": round((dd.iloc[-1] / dd.iloc[0] - 1) * 100, 1), "nifty_per_year_pct": round(((dd.iloc[-1] / dd.iloc[0]) ** (1 / yrs) - 1) * 100, 1),
            "daily_move_abs_pct": round(rr.abs().mean() * 100, 2), "daily_vol_annual_pct": round(rr.std() * (252 ** .5) * 100, 1),
            "days_move_gt1pct_per_year": round((rr.abs() > 0.01).sum() / yrs, 1),
            "rsi_time_between_32_52_pct": round(100 * ((rs >= 32) & (rs <= 52)).mean(), 1),
            "hours_rsi_above52_pct": round(100 * (rs > 52).mean(), 1), "hours_rsi_below32_pct": round(100 * (rs < 32).mean(), 1)}
out = {k: per(*v) for k, v in P.items()}
by = defaultdict(lambda: {"n": 0, "net": 0.0, "quick": 0})
for t in T.values():
    y = t["o"].year; by[y]["n"] += 1; by[y]["net"] += t["gross"] - t["cost"]; by[y]["quick"] += (t["c"] - t["o"]).days <= 5
yr = {}
for y in sorted(by):
    dd = d[d.index.year == y]; rr = ret[ret.index.year == y]
    yr[y] = {"trades": by[y]["n"], "net": round(by[y]["net"], 1), "quick_flips": by[y]["quick"], "nifty_pct": round((dd.iloc[-1] / dd.iloc[0] - 1) * 100, 1),
             "vol_annual_pct": round(rr.std() * 252 ** .5 * 100, 1)}
out["by_year"] = yr
worst = sorted(T.items(), key=lambda kv: kv[1]["gross"] - kv[1]["cost"])
out["worst_2025_26"] = [(n, str(t["o"]), str(t["c"]), t["side"], round(t["gross"] - t["cost"], 1)) for n, t in worst if t["o"] >= date(2025, 1, 1)][:8]
print(json.dumps(out, indent=1, default=str))

# ---- half-years: trend vs range, whipsaw, and what NIFTY did during each trade (MFE / MAE in the trade's favour) ----
hr = h.copy(); hr["day"] = [t.date() for t in hr.index]
sig = CS.signals(h)
def half(dt): return f"{dt.year}-H{1 if dt.month <= 6 else 2}"
H = defaultdict(lambda: {"n": 0, "net": 0.0, "quick": 0, "quick_net": 0.0, "long_net": 0.0, "mfe": [], "mae": [], "theta_like": []})
for n, t in T.items():
    k = half(t["o"]); x = H[k]; net = t["gross"] - t["cost"]
    x["n"] += 1; x["net"] += net
    if (t["c"] - t["o"]).days <= 5: x["quick"] += 1; x["quick_net"] += net
    else: x["long_net"] += net
    seg = hr[(hr.day >= t["o"]) & (hr.day <= t["c"])].close
    if len(seg) > 1:
        s0 = float(d[d.index <= str(t["o"])].iloc[-1]); sgn = 1 if t["side"] == "PE" else -1  # PE = bullish bet
        mv = (seg.astype(float) - s0) * sgn
        x["mfe"].append(float(mv.max())); x["mae"].append(float(mv.min()))
rows = []
for k in sorted(H):
    y, hh = int(k[:4]), int(k[-1]); lo = date(y, 1 if hh == 1 else 7, 1); hi = date(y, 6, 30) if hh == 1 else date(y, 12, 31)
    dd = d[(d.index >= str(lo)) & (d.index <= str(hi))]
    if len(dd) < 20: continue
    eff = abs(dd.iloc[-1] - dd.iloc[0]) / dd.diff().abs().sum()  # trend efficiency: net move / total path (1 = straight line)
    nsig = int(((sig.ts.dt.date >= lo) & (sig.ts.dt.date <= hi)).sum())
    x = H[k]
    rows.append({"half": k, "trades": x["n"], "net": round(x["net"], 1), "quick_flips": x["quick"], "quick_net": round(x["quick_net"], 1),
                 "long_net": round(x["long_net"], 1), "nifty_pct": round((dd.iloc[-1] / dd.iloc[0] - 1) * 100, 1),
                 "trend_efficiency": round(float(eff), 3), "signals": nsig,
                 "avg_mfe": round(sum(x["mfe"]) / len(x["mfe"]), 0) if x["mfe"] else None, "avg_mae": round(sum(x["mae"]) / len(x["mae"]), 0) if x["mae"] else None})
print("HALF-YEARS")
for r in rows: print(r)
# trend efficiency per period and its link to results
import statistics as st
print("corr(trend efficiency, net) over half-years:", round(st.correlation([r["trend_efficiency"] for r in rows], [r["net"] for r in rows]), 2))
print("corr(signals, net):", round(st.correlation([r["signals"] for r in rows], [r["net"] for r in rows]), 2))
# worst 2026 stretches: monthly
m26 = defaultdict(lambda: [0, 0.0])
for t in T.values():
    if t["o"].year == 2026: m26[t["o"].month][0] += 1; m26[t["o"].month][1] += t["gross"] - t["cost"]
print("2026 by month (trades, net):", {m: (v[0], round(v[1], 1)) for m, v in sorted(m26.items())})
mm = d[d.index.year == 2026].resample("ME").last(); print("NIFTY 2026 month ends:", {str(i.date())[:7]: round(float(v)) for i, v in mm.items()})
