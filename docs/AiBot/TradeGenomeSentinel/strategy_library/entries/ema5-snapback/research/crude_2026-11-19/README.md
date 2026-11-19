# EMA5 snap-back · crude oil (19 Nov 2026)

The evidence behind putting EMA5 rule 0.6 on crude, from the near-miss study (`research_ema5_near_2026-11-19`, branch
`exp/ema5-near`). That study's tests were fixed before any result was read. Crude's values are gold's ÷ 20.2 (median
ATR(5M) XAU / CL), on the 0.01 tick:
- gap 0.05, cancel 0.01, confirm 0.02, stop buffer 0.05;
- near misses from 0.02;
- size 8 quantity, fee 0.0118 % a fill.

Only the development period was read (1 Apr – 1 Aug 2026). The sealed period (1 Aug – 3 Nov) was not.

| Set (development, one trade at a time, after fees) | Trades | Won | Total | Per trade |
|---|---|---|---|---|
| Rule 0.6 as it is (gap 0.05) | 227 | 50.2 % | −7.85R | −0.035R |
| Its near misses (gap 0.02–0.05) | 194 | 58.2 % | +21.69R | +0.112R |
| Filter lowered to 0.02 (both) | 392 | 54.3 % | +16.43R | +0.042R |

- The near misses beat 99 % of 1,000 random-entry runs.
- The forward replay (3 – 18 Nov) has rule 0.6 at −0.12R on 23 trades, and its near misses at +6.34R on 28.

**Reading.**
- The rule as it is shows no edge on crude.
- Its near-miss band is the only result of the study that passed the history test. Five markets were tested, so a
  pass like this happens by chance about 1 time in 4.
- Rule 0.6 runs live on paper with near-miss messages on (owner, 19 Nov), so both build a forward record.
- Lowering the gap filter would be a new EMA5 version and the owner's decision (doc 81), only after the live record
  holds (30+ near misses).
