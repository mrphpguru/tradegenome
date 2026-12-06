# Part 2 · can a short losing trade be recognised AT ENTRY? · PRE-REGISTRATION (before any result)

Owner 6 Dec 2026 20:47 IST: "What I observe, short trades are the real reason. How to avoid them." Research only; 0.1 stays
on paper unchanged. Already tested and failed (v0.2 study): waiting 2–3 closes, last-hour-only, levels 54/31 and 55/30.

## Fixed
0.1 (strike d30, hedge, roll, NSE closes), the owner's real Kotak charges, slippage 2 / 0.5. 0.1 = +685.2 (173 trades).
A filter acts only on ENTRY: an opposite RSI signal still closes the open trade (as in 0.1); the new trade is opened only if
the filter allows it, else we stay flat until the next signal. Only information known before the signal is used: the
signal history and NIFTY daily values up to the PREVIOUS trading day's close.

## Filters (small fixed grid; the middle value is the main one, the others are neighbours)
- **a1 previous trade short**: skip if the previous signal came ≤ 5 calendar days before this one (neighbours ≤ 3, ≤ 8).
- **a2 recent flips**: skip if there were ≥ 2 signals in the 10 trading days before (neighbours ≥ 3; ≥ 2 in 5 days).
- **b daily trend**: sell PE only if the previous day's NIFTY close > its 50-day EMA; sell CE only if below
  (neighbours EMA 20, EMA 100).
- **c trend strength**: skip if the previous day's 1D ADX(14) < 20 (neighbours 15, 25).
- **d India VIX**: NOT testable — VIX is not collected (one week in 2026 only). Said so, not replaced by a guess.

## Judged (mechanical)
Pick on 2021-09 … 2024-12 only. PASS: dev net > 0.1's dev (+846.8) AND dev net > the 90th percentile of 100 runs that skip
the same NUMBER of signals at random (the right control for a filter) AND dev without its best 3 trades > 0 AND at least
one neighbour also passes. Reported for every filter: signals skipped, of those how many were 0.1's short losers
(≤ 5 days, net < 0) vs long winners (> 5 days, net > 0), all / 2021–24 / 2025–26 / 2026, worst fall, trades.
2025–26 has been seen; it is shown, not used to pick. Forward paper is the clean test.
