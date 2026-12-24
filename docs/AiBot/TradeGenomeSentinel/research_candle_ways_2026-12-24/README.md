# Candle shapes: engulfing, rejection, strong, inside then a break, side by side (TODO CD-5)

Pre-registration, written and committed **before any result was read** (24 Dec 2026). Owner: "Yes, build it", plan step
"side-by-side test after costs". Experiment only (doc 81): nothing in Sentinel reads this folder, nothing goes on paper or live.

## What is tested

Four starts, builder block `candle_shape` (Mark Library `marks/candles.py`): `engulfing`, `rejection`, `strong`, `inside_break`.

**Base version, the only one that can pass** (same for all four): the shape closes at the last swing high or low (swing 5; a buy
at the low, a sell at the high), any size; 15M; Monday to Friday, all hours, at most 3 trades a day one after another; in at the
close; stop at the far end of the shape, at least 1 ATR(14) away; target 2 R; no other exit (the engine closes after 3 days).

**Neighbours**, one change each, never picked as the winner: `anywhere`, `at_level` (previous day and Asian session high / low),
`tall_1atr` (shape at least 1 ATR tall), `tf_30m`, `target_3r`.

Four shapes x six versions x four markets = 96 runs. Sixteen of them (the base) decide.

## Data, dates, costs, controls, pass line

Exactly as the trend line study (`../research_trend_line_ways_2026-12-24/README.md`; its `run.py` is loaded, not copied):
gold, silver, crude, natural gas; development = first day of data to 23 Oct 2026; sealed = 24 Oct to 23 Dec 2026, opened
only for a candidate, once; fees + slippage in, **funding not counted**; controls `flip` and `random`, 1,000 runs each; all
six development checks must pass (60 trades, net above 0 also at double cost, both halves, without the best three, beats
99 % of random and 95 % of flip, 3 of 5 neighbours above 0). Sealed: 15 trades, net above 0, ahead of 80 % of flip.

This is the fourth study on the same months (64 base runs in all), so a pass is a lead, not an edge.

## Known before the test (not clean)

- Gold's sealed months were used once by the trend line `break` run; no candle result was read there.
- During the build, starts per day were counted and one story per shape was read on repo gold (to October). No R result was printed.
- Trend lines, levels and structure all failed with the same exits, so the starting guess is "no edge".
- **Added 24 Dec 2026, after the registration and before any study result was read here:** the first builder test on the T40 (draft 60,
  run 53) ran engulfing at the previous day's high or low on gold 15M up to 23 December (stop 1.5 ATR, target 2 R): 86 trades, 43 %
  won, +₹9,469 after ₹3,031 of costs. So gold's sealed months are partly seen for engulfing at a level. That is a neighbour
  (`at_level`), which can never win; a sealed pass of gold `engulfing` would still be weaker evidence. Rules and pass line unchanged.
