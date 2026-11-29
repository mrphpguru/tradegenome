"""Phase 2b (EXPLORATORY): features at entry vs outcome for every rule-0.1 trade, 5M, all markets, development.
Outcome in R before fees (gross_r) and after (net_r). Ideas found here are re-tested as variants."""
import csv
from collections import defaultdict
import numpy as np
import load
from engine import Market, Params
from metrics import RESULTS

def feats(M, t):
    st, c = t.setup, M.cd
    i, s = st.c0, st.side
    e20, e50, e200 = M.ema(20), M.ema(50), M.ema(200)
    atr = M.atr[i]
    return {"market": M.mk, "side": s, "gross_r": t.gross / t.risk, "net_r": t.r, "win": int(t.net > 0),
            "ema50_with": int((c.c[i] - e50[i]) * s > 0), "ema50_slope_with": int((e50[i] - e50[i - 3]) * s > 0),
            "ema50_both": int((c.c[i] - e50[i]) * s > 0 and (e50[i] - e50[i - 3]) * s > 0),
            "ema200_with": int((c.c[i] - e200[i]) * s > 0),
            "ema20_slope_with": int((e20[i] - e20[i - 3]) * s > 0),
            "h1_with": int(M.h1_up[i] if s == 1 else M.h1_dn[i]),
            "risk_atr": t.risk / atr, "risk_x_cost": t.risk / M.cost(st.entry),
            "c0_body_atr": abs(c.c[i] - c.o[i]) / atr, "c0_close_from_ema_atr": s * (c.c[i] - e20[i]) / atr,
            "bars_below_before": int(sum(1 for k in range(max(i - 10, 0), i) if (c.c[k] - e20[k]) * s <= 0)),
            "session": load.session_of(st.t_entry, M.mk)}

rows = []
for mk in load.MARKETS:
    M = Market(mk, 5)
    rows += [feats(M, t) for t in M.run(Params())[0]]
with (RESULTS / "diag_trades.csv").open("w", newline="") as fh:
    w = csv.DictWriter(fh, fieldnames=list(rows[0])); w.writeheader(); w.writerows(rows)

def table(rs, key):
    raw = [r[key] for r in rs]
    if isinstance(raw[0], str) or len(set(raw)) <= 3:
        groups = {v: [r for r in rs if r[key] == v] for v in sorted(set(raw))}
    else:
        ed = np.quantile(raw, np.linspace(0, 1, 6))
        groups = {f"{ed[k]:.2f}-{ed[k+1]:.2f}": [r for r in rs if ed[k] <= r[key] and (r[key] < ed[k+1] or k == 4)] for k in range(5)}
    out = [f"\n## {key}", "| bucket | n | win % | gross R | net R |", "|---|---:|---:|---:|---:|"]
    for g, x in groups.items():
        if x:
            out.append(f"| {g} | {len(x)} | {100*np.mean([y['win'] for y in x]):.1f} | {np.mean([y['gross_r'] for y in x]):+.3f} | {np.mean([y['net_r'] for y in x]):+.3f} |")
    return "\n".join(out)

md = [f"# Diagnostics (EXPLORATORY) — {len(rows)} rule-0.1 trades, 5M, all markets, development",
      "Gross R before fees; break-even at 1:2 with no fees = 0. Pooled first, then the trend split per market."]
for k in ["ema50_both", "ema50_with", "ema50_slope_with", "ema200_with", "ema20_slope_with", "h1_with", "side",
          "risk_atr", "risk_x_cost", "c0_body_atr", "c0_close_from_ema_atr", "bars_below_before", "session"]:
    md.append(table(rows, k))
md.append("\n# EMA50 trend (both) per market\n| market | with: n / gross R / net R | against: n / gross R / net R |\n|---|---|---|")
for mk in load.MARKETS:
    a = [r for r in rows if r["market"] == mk and r["ema50_both"]]
    b = [r for r in rows if r["market"] == mk and not r["ema50_both"]]
    f = lambda x: f"{len(x)} / {np.mean([y['gross_r'] for y in x]):+.3f} / {np.mean([y['net_r'] for y in x]):+.3f}"
    md.append(f"| {mk} | {f(a)} | {f(b)} |")
(RESULTS / "diagnostics.md").write_text("\n".join(md)); print("\n".join(md))
