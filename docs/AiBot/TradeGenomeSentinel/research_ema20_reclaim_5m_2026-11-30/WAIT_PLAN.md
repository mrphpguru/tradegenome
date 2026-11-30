# Crude: wait, then enter — confirmation entries (30 Nov 2026, EXPLORATORY)

Owner, 30 Nov 2026: "More than half the losers go wrong from the first minute. Why not wait, then enter?"
Written before the run. Crude data to 27 Nov is all used → exploratory, judged in both halves (A = 1 Apr – 1 Aug,
B = 1 Aug – 27 Nov) and against the same-risk random control.

## The setups

The same v0.2 setups (EMA20 reclaim + pullback + break, EMA50 trend), all 380, and the v0.3 subset (prior 2 h run
≥ 0.75 ATR). The original break entry E0, its stop S (C0 low − tick) and R0 = E0 − S are the reference. The stop
never moves later; only the entry waits.

## Confirmation entries

| Id | Enter when … | Entry price |
|---|---|---|
| W0 | (baseline) at the break | E0 |
| P25 / P50 | price trades +0.25R0 / +0.5R0 beyond E0 before S is hit | E0 + x·R0 (or the minute's open if it gapped past) |
| K | the first 5M candle (from the entry candle, within 6 candles) that **closes** beyond E0, before S is hit | next minute's open |
| T10 / T15 / T30 | N minutes after E0, if S was not hit and the close is beyond E0 | next minute's open |
| RT | after price first reaches +0.5R0, a pullback back to E0 within 60 minutes (limit order), before S is hit | E0 (or the open if it gapped through) |

## Exits

Stop S. Target either **the same price as before** (E0 + 4R0) or **4R of the new risk**; each with and without
the 30-minute no-progress rule (not +0.5R of the new risk after 30 min → stop to −0.5R). Fees and slippage as before.

## Reported

Per half: setups that entered, win %, PF, net points, R per trade, worst drawdown, full stops; how many of the
"wrong from the start" setups were avoided and how many 4R winners were missed. One trade at a time and the
random control for the finalists, plus neighbours.
