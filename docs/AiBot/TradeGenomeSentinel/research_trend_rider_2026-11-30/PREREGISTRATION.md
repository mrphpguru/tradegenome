# Trend Rider tr-0.1 — pre-registration (30 Nov 2026)

Owner, 30 Nov 2026: "Ok" to doc 100 (`100_TREND_RIDER_PLAN.md`, commit `79979b62`) with every proposed default:
name Trend Rider, 15M trend, +0.5R confirmation, crypto reported apart, stage 3 uses the sealed data of gold,
silver, natgas, BTC, ETH once. **Committed before any data is read for this rule.** Doc 100 §2, §5, §6 are frozen
as written; this file adds only the exact definitions the code needs.

## Exact definitions (where doc 100 leaves a choice)

- **Candles:** 5M (3M in the timing variant) and 15M / 1H, built from the 1M caches on UTC epoch boundaries;
  metals and energy on market hours only (CME calendar), crypto 24/7 — as the earlier studies.
- **"The 15M candle before C0"** = the last 15M candle whose close is at or before C0's close.
- **1H variant:** the same four conditions on 1H candles (EMA20 / EMA50, rising over 4 candles, EMA20 above EMA50
  for 8 candles). **Both** variant: 15M and 1H conditions both true.
- **Level** = the red candle's high; R = level − (C0 low − 1 tick). The buy-stop is live from the candle after the
  red one until the end of C5 (3M variant: C5 of 3M). A C1 / C2 close below the 5M EMA20 before the fill cancels.
  Both red: C2's high replaces C1's if C1's order has not filled during C2.
- **Confirmation 0** (variant) = buy-stop at level + 1 tick.
- **Fill:** first 1M minute whose high reaches the trigger, at max(trigger, minute open). In the fill minute the stop
  counts if that minute's low reaches it; the target only if it closes beyond it.
- **Deadline:** from the fill, if the best price has not reached fill + 0.5 × (fill − stop) after 30 minutes, the
  stop moves to fill − 0.5 × (fill − stop) (only if that tightens it and is below the last close).
- **Trend exit:** at the close of each 15M candle (1H in the 1H variant), if it closes below its EMA50 (above, for
  sells), exit at that close.
- **No target** (variant): exit only by the stop, the deadline stop or the trend exit; open trades at the data end
  close at the last price (reported).
- **Size gates** use the cost at the level and ATR(14, 5M) at C0.
- **Halves** = the development period cut into two equal spans of time.
- **Random control:** same fill minute and price, coin-flip side, **same stop distance and same target distance**,
  deadline on, trend exit off (the trend exit is directional by construction, so it is not mirrored), 200 seeds.

## Development periods (only these are read in stages 1–2)

gold 19 Feb → 24 Jun · silver 19 Feb → 1 Aug · crude 1 Apr → 1 Aug (read before by other studies: a check only) ·
natgas 1 Apr → 1 Aug · BTC, ETH 9 Jan → 1 Aug 2026 (IST).

## Pass (doc 100 §6, unchanged)

Per market: ≥ 60 trades, PF net ≥ 1.20, beats the random control's 95th percentile, net > 0 without the best 3
trades, net > 0 in both halves. **tr-0.1 (or one variant) passes when ≥ 3 of the 4 CME-type markets pass and none
of them is below PF 0.9.** Stage 2 picks at most one finalist among tr-0.1 and the 12 variants of doc 100 §5,
judged by the same line. Stage 3 (sealed, one shot) as doc 100 §6.
