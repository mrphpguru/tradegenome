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

11 Dec: bias-0.1 as filter / confirmation (PREREGISTRATION_4) also fails all 15 cells; a sweep reversal is almost
never WITH the bias (0.1: 6 with, 34 against, 98 WAIT). Bias rebuilt offline with Sentinel's own code from the repo
archive (`scripts/bias_test.py regimes()`: observer_mtf.all_series on ALL raw minutes, not market-hours-filtered, else 4H
is all unknown) = 99–100 % parity with the chart cache: reusable for any study. Replay page (every trade candle by
candle, BE at 1R, 1R/2R/3R, bias) `results/replay/`, also claude.ai artifact R1Pu7yPifiZCoxD7R1Qp68.

11 Dec deep check (owner "it must work"): data + engine audit clean (0 trades changed by same-candle choices);
96 more readings (box 13–17 NY, reclaim inside box, target other box side, BE lock +0.1R, swing 1) — best 3 dev +25–43R
all lost unseen gold (−13 to −20R). Everything wins Feb–Jun, loses Jul–Oct; avg 4H box 23–49 pt → 15–21 pt after June.
BE that locks +0.1R after costs beats stop-at-entry (gives up 6 winners/16R, saves 26 losers/33R) but can't fix the entry.

11 Dec loss study: 105 losers = 38 wrong from start, 32 up then stop, 32 BE; 24 of 71 stops later hit 3R. Wider
SL / kept target / re-entry (PREREGISTRATION_6, 32 cells) gave 0 candidates; best dev cell −27R later. Owner: keep
researching, no paper/delete yet.

11 Dec: second-sweep entry fails (too few trades); 16–20 box broken 98 % of sessions (not a real liquidity level);
prior-day H/L level: all cells win Feb–Jun, all lose Jul–Nov. ~200 cells, all flip at end-June: needs longer gold
history (more regimes) before any further reversal study.

11 Dec long history (PREREGISTRATION_9, run on the T40, commit f81c9fd0): the T40 has NO gold/silver 1M that trades
Asia hours before Jan 2026 — only CoinDCX XAUUSDT perp from 9 Jan (silver 19 Jan); storage/bot-backtest gold is the
same feed; no CME/OANDA gold in MySQL; MCX closed then. Whole series: 0.1 −3.1R, 0.2 +4.9R, grid5 #1 +25.1R (PF 1.30,
beats 78 %), P −0.4R; all win to June, lose after; silver all negative. Forward month 11 Nov–10 Dec: gold 0.1 +6.5R /
15 trades (not significant). Nothing passes. A real multi-year test needs an outside long gold 1M series (owner's call).

**Why:** third sweep-and-shift study with no edge (with [[smc-ob-ote-research]] and the 8 Dec Asia sweep → London
reversal, [[asia-box-breakout]]): sweep reversal direction is a coin flip on gold; a 1M FVG entry does not fix it.
**How to apply:** do not re-propose sweep → shift → FVG/OB entries on gold/silver without a genuinely new
ingredient; the owner still chooses archive or delete (doc 81 §3). Fees were not the problem (median stop 7.6–9 pts).

**11 Dec 5M (PREREGISTRATION_10) → LIVE ON PAPER (owner "Ok let's deploy, today data as paper live"):** the same
frozen rules on 5M: grid5 #1 (13–17 NY box, other side of the box as target, FVG middle limit, BE lock +0.1R) passed on
gold — 48 trades, +22.0R, PF 2.19, beats 99.7 %, halves +17.0/+5.0R, silver +2.8R. Weak: 3M −4.7R, 15M −4.6R, 5M candle
start moved 1–4 min −4.5…+22R (avg +9.6R), crude +7.4R (not above random), natgas −9.3R. Live engine `alerts/asiafvg.py`
(engine `asiafvg`, registry `asia-sweep-fvg`, doc 112), exact parity 48 / +21.95R; paper from 11 Dec IST, judge at ~30
trades (~7 months). Research copied to the library entry (checked identical); `exp/asia-sweep-fvg` + worktree DELETED 11 Dec (owner "Sure", doc 81; last tip 906c41d3). Bias / session / liquidity tables fill by themselves in the strategy-stats job (no conditions file needed: no ema200 condition; build-sessions is ngfvg only).
1M lesson stands: on 1M gold, costs (~1 pt a round trip) eat the whole edge of a ~10 pt stop.
