# Asia sweep FVG · pre-registration 10: the same rules on 5M and 15M candles (owner 11 Dec 2026 14:01 IST "Yes")

Written before any 5M/15M result is read. Why: on 1M the gold stop averages ~10 pt and costs (~1 pt fees + slippage)
take ~20R of a +17.5R gross edge (rule 0.1); reversing the signal loses too (exploratory, 11 Dec). Bigger candles give
bigger stops, so costs are a smaller share.

Data: `load_long.py` (CoinDCX XAUUSDT / XAGUSDT perps, 9/19 Jan – 10 Dec 2026), 1M market-hour candles grouped into
5M / 15M buckets (open first, high max, low min, close last). Costs as load.py.
Rules frozen, no new search: 0.1, 0.2, grid5 #1, P (as in `long.py` RULES). The only translation to bigger candles:
swing = 2 candles, FVG = 3 candles, the limit waits 5 candles (`wait` = 5 × tf minutes), the box/prior-day minimum
candle counts divided by tf. Everything else (box hours, window, 3R / box target, BE lock, min stop 3× costs) unchanged.
8 cells (4 rules × 2 sizes).

Pass line (a cell "holds"): gold over the whole series net > 0, PF ≥ 1.2, beats ≥ 90 % of same-risk coin flips, both
halves net > 0, ≥ 30 trades; AND silver net > 0 on the same cell. With 8 cells, one pass is still treated as "worth a
sealed forward test", not as an edge. Also reported: win %, average win/loss points, average stop, costs as R.
Results: `results/tf_<market>.json` + REPORT section. Nothing in Sentinel changes.

## Addendum (owner 11 Dec 14:24 IST "test crude and natural gas too"), written before any crude/natgas result
Same 4 rules × 1M/3M/5M/15M on CoinDCX CLUSDT (52931) and NATGASUSDT (52932), 1 Apr – 10 Dec 2026 (all they have).
Costs from instrument/profile.py: fee 0.0118 %/fill both; slippage = SL buffer = 0.01 (crude), 0.001 (natgas).
The one question read: does **grid5 #1 on 5M** replicate (net > 0 on each market, and beats ≥ 80 %)? Every other cell
is descriptive only (32 cells: chance alone makes some look good).
