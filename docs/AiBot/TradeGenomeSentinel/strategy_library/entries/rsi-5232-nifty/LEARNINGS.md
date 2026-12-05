# rsi-5232-nifty · learning log (doc 101 §7)

Append-only, dated, never rewritten. One entry per observation: what was seen, the evidence (n), the reason codes, the decision.

## 2026-12-06 · backtest (research_nifty_rsi_5232_2026-12-06)
- The developer's trade list (141 trades) has real prices but leaves out ~12 losing signals (≈ −560 pts) and one price
  is wrong (5.38 vs NSE 69.25). Lesson: an outside track record is checked signal by signal before it is believed.
- Costs (charges + 2 pts slippage a side on the quarterly) were 70 % of the gross over 2021–26. The quarterly bid/ask is
  the biggest unknown: the paper record fills at live bid/ask and measures it.
- NSE lists far quarterly strikes only every 1,000–1,500 points since 2023 (500 in 2021): "multiple of 500" now means
  one of a few strikes; the delta rule picks among them.
- Every strike rule beat its coin-flip control in development; none was positive in 2026 (to Oct).
