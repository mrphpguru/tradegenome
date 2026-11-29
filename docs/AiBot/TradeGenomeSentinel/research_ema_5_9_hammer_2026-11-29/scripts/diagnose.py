"""Phase 2b (EXPLORATORY): what separates winning from losing rule-0.1 trades? Development only.

Every trade of rule 0.1 (and of a wider net: window 10, wick 1.5 — more samples) gets features known at the entry; the
outcome is the gross result in ATR units (direction quality, before fees) and the net result in points. Buckets by
quintile, pooled over markets (each market's numbers in its own ATR so they can be pooled). Ideas found here are
re-tested as their own variants; nothing here is a result on its own.
"""
import csv
import sys
from collections import defaultdict

import numpy as np

import load
from engine import Market, Params
from metrics import RESULTS, pf


def features(M: Market, t) -> dict:
    st, c = t.setup, M.cd
    f, s = M.ema(5), M.ema(9)
    j, i = st.hc, st.c0
    atr = M.atr[j]
    body = abs(c.c[j] - c.o[j])
    rng = c.h[j] - c.l[j]
    cost = 2 * M.m.fee_rate * st.entry + 2 * M.m.slip
    e200 = M.ema(200)
    hour = int((st.t_entry // 3_600_000) % 24)
    return {
        "market": M.mk, "tf": M.tf, "side": st.side,
        "gross_atr": t.gross / atr, "net_pts": t.net, "net_atr": t.net / atr, "win": int(t.net > 0),
        "reason": t.reason,
        "risk_atr": t.risk / atr, "risk_x_cost": t.risk / cost, "range_atr": rng / atr,
        "body_frac": body / rng if rng else 0, "bars_since_cross": j - i,
        "spread_atr": abs(f[j] - s[j]) / atr,
        "pre_move_atr": st.side * (c.c[i] - c.c[max(i - 10, 0)]) / atr,  # move into the cross, in trade direction
        "cross_bar_atr": (c.h[i] - c.l[i]) / atr,
        "with_h1": int(M.h1_up[j] if st.side == 1 else M.h1_dn[j]),
        "with_ema200": int((c.c[j] > e200[j]) if st.side == 1 else (c.c[j] < e200[j])),
        "atr_pct": 100 * atr / c.c[j],
        "hour_utc": hour, "session": load.session_of(st.t_entry, M.mk),
        "touch": "both" if (min(c.o[j], c.c[j]) <= f[j] <= max(c.o[j], c.c[j]) and
                            min(c.o[j], c.c[j]) <= s[j] <= max(c.o[j], c.c[j])) else
                 ("ema5" if min(c.o[j], c.c[j]) <= f[j] <= max(c.o[j], c.c[j]) else "ema9"),
        "color_with": int(np.sign(c.c[j] - c.o[j]) == st.side),
    }


def table(rows, key, label, q=5):
    raw = [r[key] for r in rows]
    if isinstance(raw[0], str) or len(set(raw)) <= 6:
        groups = {v: [r for r in rows if r[key] == v] for v in sorted(set(raw))}
    else:
        vals = np.array(raw, dtype=float)
        edges = np.quantile(vals, np.linspace(0, 1, q + 1))
        groups = {}
        for k in range(q):
            lo, hi = edges[k], edges[k + 1]
            groups[f"{lo:.2f}-{hi:.2f}"] = [r for r in rows if lo <= r[key] <= hi if k == q - 1 or r[key] < hi]
    out = [f"\n## {label} ({key})", "| bucket | n | win % | gross ATR/trade | net ATR/trade |", "|---|---:|---:|---:|---:|"]
    for g, rs in groups.items():
        if not rs:
            continue
        ga = np.mean([x["gross_atr"] for x in rs])
        na = np.mean([x["net_atr"] for x in rs])
        out.append(f"| {g} | {len(rs)} | {100*np.mean([x['win'] for x in rs]):.1f} | {ga:+.3f} | {na:+.3f} |")
    return "\n".join(out)


if __name__ == "__main__":
    tfs = (3, 5)
    allrows = []
    for mk in load.MARKETS:
        for tf in tfs:
            M = Market(mk, tf)
            for P in (Params(tf=tf, window=10, wick=1.5),):
                trades, _ = M.run(P)
                allrows += [features(M, t) for t in trades]
    with (RESULTS / "diag_trades.csv").open("w", newline="") as fh:
        w = csv.DictWriter(fh, fieldnames=list(allrows[0]))
        w.writeheader()
        w.writerows(allrows)
    keys = [("risk_x_cost", "Risk vs round-trip cost"), ("risk_atr", "Risk in ATR"), ("range_atr", "Hammer range in ATR"),
            ("body_frac", "Body share of the range"), ("bars_since_cross", "Candles from cross to hammer"),
            ("spread_atr", "EMA5-EMA9 spread in ATR"), ("pre_move_atr", "Move into the cross (10 bars, ATR)"),
            ("cross_bar_atr", "Cross candle range in ATR"), ("with_h1", "With the 1H EMA20 trend"),
            ("with_ema200", "With the EMA200 (same TF)"), ("atr_pct", "ATR as % of price (volatility)"),
            ("hour_utc", "Hour (UTC)"), ("side", "Side"), ("touch", "Which EMA the body touches"),
            ("color_with", "Body colour with the trade")]
    md = [f"# Diagnostics (EXPLORATORY) — {len(allrows)} trades, all markets, 3M + 5M, window 10, wick 1.5, development",
          "Outcome per trade in the market's own ATR (gross = before fees)."]
    for name in ("all",) + tuple(load.MARKETS):
        rows = allrows if name == "all" else [r for r in allrows if r["market"] == name]
        if name != "all":
            md.append(f"\n# {name}: n={len(rows)}, gross ATR/trade {np.mean([r['gross_atr'] for r in rows]):+.3f}, "
                      f"net {np.mean([r['net_atr'] for r in rows]):+.3f}")
            continue
        for k, lab in keys:
            if k == "hour_utc":
                continue
            md.append(table(rows, k, lab))
        sess = defaultdict(list)
        for r in rows:
            sess[r["session"]].append(r)
        md.append("\n## Session\n| session | n | win % | gross ATR | net ATR |\n|---|---:|---:|---:|---:|")
        for k2, rs in sorted(sess.items()):
            md.append(f"| {k2} | {len(rs)} | {100*np.mean([x['win'] for x in rs]):.1f} | "
                      f"{np.mean([x['gross_atr'] for x in rs]):+.3f} | {np.mean([x['net_atr'] for x in rs]):+.3f} |")
    (RESULTS / "diagnostics.md").write_text("\n".join(md))
    print("\n".join(md))
