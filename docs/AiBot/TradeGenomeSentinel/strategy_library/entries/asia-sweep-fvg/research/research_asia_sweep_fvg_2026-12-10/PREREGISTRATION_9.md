# Asia sweep FVG · pre-registration 9: long gold history, many regimes (owner 11 Dec 2026 13:26 IST "Yes do")

Written before any longer history is read. Run on the T40 (read-only MySQL), in the worktree `~/sentinel/tg-asia-sweep-fvg`.

## Data
The longest canonical gold 1M series in `instrument_bars` that **trades 20:00–04:00 New York** (CME Globex hours or a
24-hour venue). MCX gold does not qualify (closed in those hours). No vendor mixing (memory `feedback-no-vendor-mixing`):
one source per series; other minutes are gaps. Silver the same way, for replication. Plus the CoinDCX month the repo
archive lacks (11 Nov – 10 Dec 2026): the forward check.

## Frozen rules (no change, no new search)
- 0.1 as written · 0.2 (FVG middle, no BE) · grid5 #1 (box 13–17 NY, other side of box, middle, BE lock +0.1R)
- P: prior NY day high/low level, FVG middle, BE lock +0.1R, window to 02:00 (best of PREREGISTRATION_8)
Costs: the series' own venue (CoinDCX 0.01 %/fill; CME: $ per contract from the repo's cost tables if present, else
0.10 pt + 0.02 % round trip, stated), slippage 0.10 pt on stops.

## Questions and pass lines
1. **Across years:** per calendar year net R, PF, trades, beats-random. A rule "holds" only if net > 0 in at least 2/3
   of the years and over all years, and beats ≥ 90 % of same-risk coin flips over all years.
2. **Regime:** each session is tagged causally by the trailing 20-session average 20–24 NY range, in terciles fixed on
   the first half of the history. A regime idea holds only if the same tercile is net positive in both halves of the
   history AND in at least 2/3 of years. (Lesson 4: report n per cell; under ~30 trades a cell is not read.)
3. **Forward month** (CoinDCX 11 Nov – 10 Dec): reported for every frozen rule, read once.

Nothing is changed in Sentinel. Results: `results/long_*.json` + REPORT.md section, pushed to `exp/asia-sweep-fvg`.
