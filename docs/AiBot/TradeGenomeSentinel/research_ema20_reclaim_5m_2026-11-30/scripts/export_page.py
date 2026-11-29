"""Builds results/crude_ema50.html: the candidate crude + EMA50 trend (rule 0.1 + trend=ema50), development only.
Data are embedded in the page (template: scripts/crude_ema50_template.html)."""
import json
from datetime import UTC, datetime
from pathlib import Path

import numpy as np

import load
import metrics
from engine import IST_MS, Market, Params

HERE = Path(__file__).resolve().parent
P = Params(trend="ema50")
BASE = Params()


def ist(ms: int) -> str:
    return datetime.fromtimestamp((ms + IST_MS) / 1000, UTC).strftime("%Y-%m-%d %H:%M")


def r2(x: float) -> float:
    return round(float(x), 3)


M = Market("crude", 5)
res, trades = metrics.evaluate(M, P)
base, btrades = metrics.evaluate(M, BASE)
c, m = M.cd, M.m
e20, e50 = M.ema(20), M.ema(50)

# random control curves (same entries, coin-flip side, same risk)
same = np.array([t.net for t in trades])
opp = np.array([(lambda x: np.nan if x is None else x.net)(M.walk(t.setup, P, side=-t.setup.side, risk=t.risk))
                for t in trades])
opp = np.where(np.isnan(opp), 0.0, opp)
rng = np.random.default_rng(20261130)
curves = np.array([np.cumsum(np.where(rng.random(len(trades)) < 0.5, same, opp)) for _ in range(metrics.SEEDS)])
band = {"p5": [r2(x) for x in np.percentile(curves, 5, axis=0)],
        "p50": [r2(x) for x in np.percentile(curves, 50, axis=0)],
        "p95": [r2(x) for x in np.percentile(curves, 95, axis=0)]}
base_eq = np.cumsum([t.net for t in btrades])

rows = []
for n, t in enumerate(trades):
    st = t.setup
    i = st.c0
    ec = int(M.cidx[st.emin]) if hasattr(M, "cidx") else int(np.searchsorted(c.m0, st.emin, side="right") - 1)
    xc = int(np.searchsorted(c.m0, t.xmin, side="right") - 1)
    a, b = max(i - 24, 0), min(xc + 6, len(c.t) - 1)
    if b - a > 90:
        b = a + 90
    tgt = st.entry + st.side * P.rr * t.risk
    rows.append({
        "n": n + 1, "side": "buy" if st.side == 1 else "sell", "entry_ist": ist(st.t_entry), "exit_ist": ist(int(m.t[t.xmin])),
        "session": load.session_of(st.t_entry, "crude"), "entry": r2(st.entry), "stop": r2(st.stop), "target": r2(tgt),
        "exit": r2(t.exit), "reason": t.reason, "risk": r2(t.risk), "gross": r2(t.gross), "net": r2(t.net), "r": r2(t.r),
        "mins": int(t.xmin - st.emin + 1),
        "chart": {"t0": int(c.t[a]), "o": [r2(x) for x in c.o[a:b + 1]], "h": [r2(x) for x in c.h[a:b + 1]],
                  "l": [r2(x) for x in c.l[a:b + 1]], "c": [r2(x) for x in c.c[a:b + 1]],
                  "e20": [r2(x) for x in e20[a:b + 1]], "e50": [r2(x) for x in e50[a:b + 1]],
                  "times": [ist(int(x))[11:] for x in c.t[a:b + 1]], "dates": [ist(int(x))[:10] for x in c.t[a:b + 1]],
                  "c0": i - a, "entry": ec - a, "exit": xc - a},
    })

neigh = json.loads((HERE.parent / "results" / "neighbours.json").read_text())
nb = [{"tf": r["tf"], "ema": r["params"]["ema"], "trades": r["trades"], "pf": r["pf"], "pf_gross": r["pf_gross"],
       "win": r["win_pct"], "p95": r["random"]["p95_pf"], "net": r2(r["total_net_pts"])}
      for r in neigh if r["market"] == "crude" and r["params"].get("trend") == "ema50"]
nb.append({"tf": 5, "ema": 20, "trades": res["trades"], "pf": res["pf"], "pf_gross": res["pf_gross"], "win": res["win_pct"],
           "p95": res["random"]["p95_pf"], "net": r2(res["total_net_pts"])})
nb.sort(key=lambda x: (x["ema"] != 20, x["tf"], x["ema"]))

data = {
    "summary": {k: res[k] for k in ("trades", "win_pct", "pf", "pf_gross", "avg_r", "total_net_pts", "total_gross_pts",
                                    "max_dd_pts", "worst_streak", "median_hold_min", "thirds_net_pts", "net_wo_best3",
                                    "avg_risk_pts", "exits", "skipped", "setups")},
    "base": {k: base[k] for k in ("trades", "win_pct", "pf", "pf_gross", "total_net_pts", "max_dd_pts")},
    "random": res["random"], "verdict": res["verdict"], "by_side": res["by_side"], "by_session": res["by_session"],
    "by_month": res["by_month"], "band": band, "base_eq": [r2(x) for x in base_eq],
    "base_dates": [ist(t.setup.t_entry)[:10] for t in btrades],
    "trades": rows, "neighbours": nb,
    "period": [ist(m.dev[0]), ist(m.dev[1])], "data_sha256": m.sha256[:12],
    "costs": {"fee_rate": m.fee_rate, "slip": m.slip},
}
tpl = (HERE / "crude_ema50_template.html").read_text()
out = HERE.parent / "results" / "crude_ema50.html"
out.write_text(tpl.replace("/*DATA*/null", json.dumps(data, separators=(",", ":"))))
print(out, out.stat().st_size // 1024, "KB", res["trades"], "trades")
