# Order blocks and supply / demand zones, side by side (TODO OB-3)

Pre-registration, written and committed **before any result was read** (24 Dec 2026). Owner: "Yes, build it", plan step
"side-by-side test after costs". Experiment only (doc 81): nothing in Sentinel reads this folder, nothing goes on paper or live.

## What is tested

Eight starts, builder block `zone` (Mark Library `marks/zones.py`): two zones (`order_block`, `supply_demand`) x what price does there
(`bounce`, `retest`, `sweep`, `break`), each named `zone.what`. A bounce or sweep counts on price's first comeback only.

**Base version, the only one that can pass** (same for all eight): the library's own settings (order block: swing 5; supply / demand: a
close 2 ATR away within 3 candles); 15M; Monday to Friday, all hours, at most 3 trades a day one after another; in at the close; stop at
the zone's far edge, at least 1 ATR(14) away; target 2 R; no other exit (the engine closes after 3 days).

**Neighbours**, one change each, never picked as the winner: `size_smaller` (swing 3; move 1.5 ATR), `size_bigger` (swing 8; move 3 ATR),
each zone using only its own of the two; `stop_1_5atr`, `tf_30m`, `target_3r`.

Eight starts x six versions x four markets = 192 runs. Thirty-two of them (the base) decide.

## Data, dates, costs, controls, pass line

Exactly as the trend line study (`../research_trend_line_ways_2026-12-24/README.md`; its `run.py` is loaded, not copied):
gold, silver, crude, natural gas; development = first day of data to 23 Oct 2026; sealed = 24 Oct to 23 Dec 2026, opened
only for a candidate, once; fees + slippage in, **funding not counted**; controls `flip` and `random`, 1,000 runs each; all
six development checks must pass (60 trades, net above 0 also at double cost, both halves, without the best three, beats
99 % of random and 95 % of flip, 3 of 5 neighbours above 0). Sealed: 15 trades, net above 0, ahead of 80 % of flip.

This is the sixth study on the same months (144 base runs in all), so one or two starts could beat 99 % of random by luck alone:
a pass is a lead, not an edge. A start with under 60 trades is "too few", neither good nor bad; supply / demand zones are rare
(about one every second day on gold), so expect that there.

## Known before the test (not clean)

- Gold's sealed months were used once by the trend line `break` run, and were partly seen by a builder test of a candle rule.
- During the build, zones and events per day were counted on repo gold (to October) and four trade stories were opened to check the
  drawing; they showed two wins and two losses. No total was printed and no setting was changed after it.
- Earlier order block research (memory `smc-ob-ote-research`, 5 Dec) failed on NIFTY and four markets with another entry.
- Every price action piece so far failed with the same exits, so the starting guess is "no edge".

## Result (24 Dec 2026, T40, script unchanged, code 4d5e3cc0): no start holds up

Of 32 base runs one passed every development check: crude, `supply_demand.break` (60 trades, +22.29 R net). Its one sealed run
(24 Oct to 23 Dec) FAILED: 14 trades (15 needed), 28.6 % won, -2.89 R net, ahead of 48.4 % of flip (80 needed). All others failed in
development. Crude's sealed months are now used for `supply_demand.break`. Full table: `results/report_dev.md`. Nothing is tuned on
these months.
