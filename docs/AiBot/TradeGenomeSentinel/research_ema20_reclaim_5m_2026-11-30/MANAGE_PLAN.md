# Crude trade management study: fewer stop hits, smarter break-even (30 Nov 2026, EXPLORATORY)

Owner, 30 Nov 2026: "First I want to put all intelligence on crude. As we analysed winning trades becoming losers —
can we manage so that we minimise SL hits, or moving to BE, or any idea. Need further investigation."
Written before the run. All crude data to 27 Nov is already used → exploratory; every rule is judged on both halves
(A = 1 Apr – 1 Aug, B = 1 Aug – 27 Nov) and the next clean data is crude from 30 Nov on.

## Entries

The v0.2 entries (EMA20 reclaim + pullback + break, EMA50 trend), 380 setups, each scored on its own; and the v0.3
subset (prior 2 h run ≥ 0.75 ATR). Baselines: fixed stop, target 2R and 4R, no management.

## Management rules (each alone vs its baseline, then the best combined)

| Group | Rule | Values |
|---|---|---|
| Early invalidation | exit at the close of a 5M candle that closes back beyond EMA20 against the trade | within the first 1 / 2 / 3 / 6 candles, or any time before +1R |
| | exit at the close of a 5M candle that closes back beyond the entry (failed break) | same windows |
| No progress | if the best move is still < +0.5R after N minutes: exit at market / stop to −0.5R | N = 15 / 30 / 60 / 120 |
| Soft break-even | at +X R move the stop to Y R | X = 1 / 1.5 / 2; Y = −0.5 / −0.25 / 0 / +0.25 |
| Confirmed break-even | as soft BE, but only after a 5M candle **closes** beyond +X R | same |
| Timed break-even | as soft BE, but only once the trade is ≥ T minutes old | T = 30 / 60 / 120 |
| Structure trail | from +X R the stop sits 1 tick beyond the latest confirmed 5M swing (2 candles each side) formed after entry | X = 1 / 1.5 / 2 / 3 |
| Partial | book ⅓ or ½ at +2R, the rest to the target or the structure trail | |

## What is reported for every rule

Per half: trades, win %, PF, net points, R a trade, **R saved on baseline losers** and **R given up on baseline
winners** (the trade-off in one line), and how many baseline losers that had been ≥ +1R ("converted") it rescued.
A rule is a candidate only if it beats its baseline in **both** halves.
