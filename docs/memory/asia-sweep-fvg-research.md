---
name: asia-sweep-fvg-research
description: "10 Dec 2026: YouTube gold Asia rule (4H box sweep → 1M MSS + FVG, TP 3R, BE 1R) FAILED on gold + silver; exp/asia-sweep-fvg"
metadata:
  type: project
---

Owner 10 Dec 2026 sent a YouTube rule ("Gold Asian Session Strategy 2026"): box = 4H candle 16:00–20:00 NY, trades
20:00–24:00 NY, sweep of the box, 1M market structure shift + FVG, limit at the FVG within minutes, SL past the sweep,
TP 3R, BE at 1R. Plan agreed, then "You have all permission". Branch `exp/asia-sweep-fvg` (pushed), folder
`research_asia_sweep_fvg_2026-12-10` (PREREGISTRATION, PREREGISTRATION_2, REPORT, scripts reading the repo day
archives, results/index.html). Data CoinDCX 1M 19 Feb – 10 Nov 2026 (repo archive; cloud session, no T40 MySQL).

Result: rule as written, gold development 65 trades +4.3R PF 1.12, beats only 75 % of same-risk coin flips (FAIL);
all gold history −11.5R / 138, silver −17.4R. Best of 12 pre-set cells, 0.2 (FVG middle, no BE), +19.9R in
development but gold validation −10.4R, holdout −6.1R, silver dev −6.4R (silver sealed +12.1R): FAIL. Buys lost every run.

11 Dec (owner "try all different possibilities"): 7,776-cell pre-registered grid (box, window, swing, FVG in leg vs
made by the shift, EMA200 trend, entry edge/middle/far, wait, min stop, TP 2-4R, BE); 3 best development families all
lost on unseen gold (−14 to −22R); all cells: 11 % positive unseen vs 75 % in development, rank corr −0.06. Dead.

**Why:** third sweep-and-shift study with no edge (with [[smc-ob-ote-research]] and the 8 Dec Asia sweep → London
reversal, [[asia-box-breakout]]): sweep reversal direction is a coin flip on gold; a 1M FVG entry does not fix it.
**How to apply:** do not re-propose sweep → shift → FVG/OB entries on gold/silver without a genuinely new
ingredient; the owner still chooses archive or delete (doc 81 §3). Fees were not the problem (median stop 7.6–9 pts).
