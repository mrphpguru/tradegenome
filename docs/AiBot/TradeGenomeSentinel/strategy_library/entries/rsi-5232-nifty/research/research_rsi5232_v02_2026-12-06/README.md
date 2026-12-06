# RSI 52/32 NIFTY · version 0.2 study (6 Dec 2026) — RESULT: no variant qualifies; keep 0.1

Owner 6 Dec 2026: "Do test using 1, 3, 4" (1 wait for the flip to hold, 3 take profit / profit lock, 4 skip event days).
Pre-registration (committed before any result): `PREREGISTRATION.md`. Script: `scripts/v02.py` (imports the 0.1 study's
backtest unchanged; 0.1 reproduces +575.3 points, 173 trades). Data: instrument_bars NIFTY 1M + NSE bhavcopy chains,
exported read-only (not in git). Run: `python3 scripts/v02.py <data dir> 100`.

## Result (points per lot after NSE charges and slippage; ₹ = × 65)
dev = 2021-09…2024-12 (where a variant is picked) · conf = 2025-01…2026-12 · coin p90 = 90th percentile of 100 coin-flip runs.

| variant | trades | dev | coin p90 (dev) | conf | all | ₹ all | deepest fall | dev without best 3 | passes dev? |
|---|---|---|---|---|---|---|---|---|---|
| 0.1 (now on paper) | 173 | +785.4 | 624.1 | −210.1 | +575.3 | +37,394 | −1,252.7 | +90.6 | — |
| 1a confirm-2 | 143 | +575.1 | 490.5 | −843.0 | −267.9 | −17,414 | −1,393.4 | −119.4 | no |
| 1b confirm-3 | 125 | +620.5 | 809.3 | −973.5 | −353.1 | −22,952 | −1,227.2 | −74.2 | no |
| 1c daily last candle | 117 | +405.4 | 768.9 | −870.4 | −464.9 | −30,218 | −1,341.9 | −340.1 | no |
| 1d levels 55/30 | 145 | +677.3 | 492.2 | −408.4 | +268.8 | +17,472 | −1,239.7 | −17.5 | no |
| 1e levels 54/31 | 155 | +957.1 | 214.4 | −574.0 | +383.2 | +24,908 | −1,347.2 | +262.3 | yes, but island (1d fails) |
| 3a take profit 50 % | 173 | +431.9 | 281.7 | −206.8 | +225.0 | +14,625 | −1,277.5 | +8.6 | no |
| 3b take profit 40 % | 173 | +513.8 | 15.7 | −17.0 | +496.8 | +32,292 | −1,271.1 | +30.7 | no |
| 3c take profit 60 % | 173 | +7.3 | 120.9 | −147.2 | −140.0 | −9,100 | −1,159.2 | −350.6 | no |
| 3d lock after +40 | 173 | +624.3 | 657.2 | −336.3 | +288.1 | +18,726 | −1,252.7 | +16.0 | no |
| 4a skip event days | 155 | +18.1 | 536.9 | −164.2 | −146.2 | −9,503 | −1,200.9 | −658.6 | no |
| 4b skip event + day before | 147 | +742.1 | 357.2 | +58.0 | +800.1 | +52,006 | −899.6 | +65.5 | no (dev below 0.1) |

By the pre-registered rule nothing goes to confirmation: only 1e passed development and its neighbour 1d did not
(an island). The conf column is shown for information; it was not used to pick anything.

## What it says (descriptive)
1. **Waiting for the flip to hold (1a–1e) did not cut the losing quick flips profitably.** Fewer trades and fewer costs,
   but the entries come later and give up more than they save; every 1x variant is worse than 0.1 in 2025–26.
2. **Taking profit early (3a–3d) cut the winners** — the long holds (21+ days) are where 0.1 makes its money
   (+2,732 points from 26 trades); closing at 40–60 % decay or locking at break-even gave that up.
3. **Event days (4a, 4b) are a coin toss on this rule:** skipping 8 signal days changes the whole stop-and-reverse
   chain after them; 4a −146 vs 4b +800 differ only by also skipping the day before. 4b's all-period number looks good
   (+800, deepest fall −900) but it fails the development line and its neighbour collapses — that is fragility, not edge.
4. The rule is very sensitive to small changes (levels 54/31 vs 55/30: +383 vs +269; event 4a vs 4b): a sign that most
   of its result is path luck, which fits the 0.1 confirmation failing (doc 104 §4).

## Honest limits
All of 2021–2026 had been seen (0.1 study); closing prices only; BANKNIFTY replication not possible (no far-quarterly
history). Forward paper (0.1, from 7 Dec 2026) is the only clean test.

## Recommendation
No 0.2. Keep 0.1 on paper unchanged; judge it after ~30 paper trades. The owner's own insurance-cost finding is the
next real input (costs are 70 % of 0.1's gross). Owner decides: archive or delete this branch (doc 81).
