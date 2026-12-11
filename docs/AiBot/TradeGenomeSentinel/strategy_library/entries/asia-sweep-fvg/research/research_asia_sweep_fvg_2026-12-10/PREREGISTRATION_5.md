# Asia sweep FVG · pre-registration 5: readings the earlier tests missed (owner 11 Dec 2026)

Owner, 11 Dec 2026 12:50 IST: "This is the basic of scalping, so we are doing something wrong. It must work. Go deep."
Written before running. First an audit (results in REPORT.md), then the readings of the video's rule not yet tested.

## Audit done before this file
- Data: 45,360 gold 1M candles in 20:00–24:00 NY (19 Feb – 10 Nov): no flat candles, no zero volume, no missing minutes;
  median 1M range 1.77 pt; median stop 7.6 pt = 4.3 typical candles.
- Engine: 0 trades stopped on their fill candle and 0 candles touched SL and TP together, so the conservative
  same-candle choices changed nothing. Limit entries fill on a touch (generous, not harsh). Fees and slippage as before.

## New readings (96 cells, gold development 19 Feb – 24 Jun only)

| Part | Choices |
|---|---|
| Box | A 16–20 NY (as before) · **D 13–17 NY: the last broker 4H candle before the 17:00 daily close** (on a NY-close chart the candle "before Asia" is this one) |
| Sweep | as before · **reclaim: the shift candle must also close back inside the box** (a true liquidity grab, not a breakout) |
| Target | 3R · **the other side of the box** (the opposite liquidity; skip if under 1R) |
| Entry | FVG near edge · middle |
| Break-even at +1R | stop at entry (as written) · **stop locking +0.1R after costs** · none |
| Swing size | **1** (3-candle swings: the first small 1M swing, as drawn in the video) · 2 |

Window 20:00–24:00 NY, wait 5 min, minimum stop 3× cost, SL past the sweep extreme, fees + slippage, one trade a day.

## Choosing and confirming (as PREREGISTRATION_3)
Candidate: ≥ 40 trades, net > 0, PF ≥ 1.3, both development halves > 0, > 0 without the best 3, ≥ 70 % of one-step
neighbours positive, beats ≥ 90 % of same-risk coin flips. Up to 3 best from different box × sweep × target families.
One look: gold 24 Jun – 10 Nov net > 0 and PF ≥ 1.1; silver all net > 0. Pass → owner decides paper.
