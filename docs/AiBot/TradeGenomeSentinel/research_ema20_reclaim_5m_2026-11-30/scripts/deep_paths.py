"""DEEP_PLAN Part 1: the path of every v0.2 entry (crude, all data to 27 Nov) — MFE / MAE, winners turned losers."""
import csv
from datetime import datetime

import numpy as np

import load
import trail  # noqa: F401  (patches load.minutes: cache + live recorder)
from engine import Params
from metrics import RESULTS
from trail import END, IST, Trailer

HORIZON = 24 * 60  # market minutes
T = Trailer()
M, m = T.M, T.M.m
P = Params(trend="ema50")
sts = [s for s in M.setups(P) if m.dev[0] <= s.t_entry < END]
e20, e50 = M.ema(20), M.ema(50)
c5 = M.cd
LEVELS = (0.5, 1.0, 1.5, 2.0, 2.5, 3.0, 4.0, 5.0)

rows = []
for st in sts:
    s, e = st.side, st.entry
    risk = (e - st.stop) * s
    cost = M.cost(e)
    best, worst_before_best, t_best = 0.0, 0.0, 0
    worst = 0.0
    reached = {x: None for x in LEVELS}
    stop_at = None
    v02 = None  # outcome of the 2R target
    for k, mm in enumerate(range(st.emin, min(st.emin + HORIZON, len(m.t)))):
        h, l, c = m.h[mm], m.l[mm], m.c[mm]
        adv = ((l - e) * s if s == 1 else (e - h)) / risk  # most adverse in R this minute (<= 0 means against)
        if s == -1:
            adv = (e - h) / risk
        if (l <= st.stop) if s == 1 else (h >= st.stop):
            stop_at = k
            if v02 is None:
                v02 = "loss"
            break
        fav_px = (c if k == 0 else h) if s == 1 else (c if k == 0 else l)
        fav = (fav_px - e) * s / risk
        worst = min(worst, adv)
        if fav > best:
            best, t_best, worst_before_best = fav, k, worst
        for x in LEVELS:
            if reached[x] is None and fav >= x:
                reached[x] = k
        if v02 is None and fav >= 2.0:
            v02 = "win"
    if v02 is None:
        v02 = "open"
    i = st.c0
    atr = M.atr[i]
    hr = datetime.fromtimestamp(st.t_entry / 1000, IST).hour
    rows.append({
        "entry_ist": datetime.fromtimestamp(st.t_entry / 1000, IST).strftime("%Y-%m-%d %H:%M"), "side": s,
        "fold": "A" if st.t_entry < trail.SEALED_FROM else "B",
        "v02": v02, "mfe_r": round(best, 3), "t_mfe_min": t_best, "mae_before_mfe_r": round(worst_before_best, 3),
        "stopped_after_min": stop_at, "risk_r_cost": round(risk / cost, 2), "risk_atr": round(risk / atr, 3),
        **{f"hit_{x}": reached[x] is not None for x in LEVELS},
        **{f"t_{x}": reached[x] for x in LEVELS},
        "hour_ist": hr, "session": load.session_of(st.t_entry, "crude"),
        "c0_body_atr": round(abs(c5.c[i] - c5.o[i]) / atr, 3),
        "c0_close_e20_atr": round(s * (c5.c[i] - e20[i]) / atr, 3),
        "c0_close_e50_atr": round(s * (c5.c[i] - e50[i]) / atr, 3),
        "e50_slope_atr": round(s * (e50[i] - e50[i - 3]) / atr, 3),
        "e20_e50_gap_atr": round(s * (e20[i] - e50[i]) / atr, 3),
        "h1_with": int(M.h1_up[i] if s == 1 else M.h1_dn[i]),
        "bars_c0_to_entry": int(np.searchsorted(c5.m0, st.emin, side="right") - 1 - i),
        "atr_pct": round(100 * atr / c5.c[i], 4),
        "prior_run_atr": round(s * (c5.c[i] - c5.c[max(i - 24, 0)]) / atr, 3),  # 2h move into the reclaim
    })

with (RESULTS / "deep_paths.csv").open("w", newline="") as fh:
    w = csv.DictWriter(fh, fieldnames=list(rows[0])); w.writeheader(); w.writerows(rows)

R = rows
n = len(R)
loss = [r for r in R if r["v02"] == "loss"]
win = [r for r in R if r["v02"] == "win"]
conv1 = [r for r in loss if r["hit_1.0"]]
conv05 = [r for r in loss if r["hit_0.5"] and not r["hit_1.0"]]
clean = [r for r in loss if not r["hit_0.5"]]
out = [f"# Deep paths — {n} v0.2 entries (every setup, overlaps included), crude 1 Apr → 27 Nov",
       f"2R target: {len(win)} won, {len(loss)} lost, {n-len(win)-len(loss)} open at 24 h.",
       f"Losers: **{len(conv1)} had been ≥ +1R** ({100*len(conv1)/len(loss):.0f} %), {len(conv05)} reached +0.5…1R, "
       f"{len(clean)} never reached +0.5R (clean losers).", "",
       "## How far trades go before the stop (all entries)",
       "| Level | Reached before stop | Expected R if this were the target (before fees) |", "|---|---:|---:|"]
for x in LEVELS:
    p = np.mean([r[f"hit_{x}"] for r in R])
    out.append(f"| +{x}R | {100*p:.1f} % | {p*x - (1-p):+.3f} |")
fee_r = np.median([1 / r["risk_r_cost"] for r in R])
out.append(f"\nMedian round-trip cost = {fee_r:.3f} R a trade.")


def med(rs, k):
    v = [r[k] for r in rs if r[k] is not None]
    return f"{np.median(v):.2f}" if v else "–"


out += ["", "## Converted losers (≥ +1R, then stopped) vs clean losers vs winners — medians",
        "| | Winners | Converted ≥ +1R | +0.5…1R then stopped | Clean losers |", "|---|---:|---:|---:|---:|",
        f"| Trades | {len(win)} | {len(conv1)} | {len(conv05)} | {len(clean)} |"]
for k in ["mfe_r", "t_mfe_min", "stopped_after_min", "t_1.0", "mae_before_mfe_r", "risk_atr", "risk_r_cost", "c0_body_atr",
          "c0_close_e20_atr", "c0_close_e50_atr", "e50_slope_atr", "e20_e50_gap_atr", "prior_run_atr", "atr_pct",
          "bars_c0_to_entry", "hour_ist"]:
    out.append(f"| {k} | {med(win,k)} | {med(conv1,k)} | {med(conv05,k)} | {med(clean,k)} |")
out += ["", "## Converted losers: how high they went before turning",
        "| Best move before the stop | Losers |", "|---|---:|"]
for a, b in ((1, 1.25), (1.25, 1.5), (1.5, 1.75), (1.75, 2.0)):
    out.append(f"| +{a}…{b}R | {sum(1 for r in conv1 if a <= r['mfe_r'] < b)} |")
out += ["", "## Time: when does the move come?", "| Minutes to +1R | Winners (2R) | Converted losers |", "|---|---:|---:|"]
for a, b in ((0, 15), (15, 30), (30, 60), (60, 120), (120, 1440)):
    out.append(f"| {a}–{b} | {sum(1 for r in win if a <= r['t_1.0'] < b)} | {sum(1 for r in conv1 if a <= r['t_1.0'] < b)} |")
out += ["", "## Session and fold", "| | Winners | Converted | Clean losers | Win share |", "|---|---:|---:|---:|---:|"]
for key in ("session", "fold"):
    for v in sorted({r[key] for r in R}):
        a = sum(1 for r in win if r[key] == v); b = sum(1 for r in conv1 if r[key] == v); c = sum(1 for r in clean if r[key] == v)
        tot = sum(1 for r in R if r[key] == v and r["v02"] != "open")
        out.append(f"| {v} | {a} | {b} | {c} | {100*a/max(tot,1):.0f} % |")
(RESULTS / "deep_paths.md").write_text("\n".join(out))
print("\n".join(out))
