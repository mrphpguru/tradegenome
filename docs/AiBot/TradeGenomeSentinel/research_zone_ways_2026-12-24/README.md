# Zones: support / resistance, equal highs or lows, channels, side by side (TODO ZN-5)

Pre-registration, written and committed **before any result was read** (24 Dec 2026). Owner: "Yes, build it", plan step
"side-by-side test after costs". Experiment only (doc 81): nothing in Sentinel reads this folder, nothing goes on paper or live.

## What is tested

Twelve starts, builder block `zone` (Mark Library `marks/zones.py`): three zones (`sr_zone`, `equal_hl`, `channel`) x what price does
there (`bounce`, `retest`, `sweep`, `break`), each named `zone.what`.

**Base version, the only one that can pass** (same for all twelve): the library's own settings (swing 5; a support / resistance zone
needs 3 touches within 0.5 ATR); 15M; Monday to Friday, all hours, at most 3 trades a day one after another; in at the close; stop at
the zone's far edge, at least 1 ATR(14) away; target 2 R; no other exit (the engine closes after 3 days).

**Neighbours**, one change each, never picked as the winner: `swing_3`, `swing_8`, `stop_1_5atr`, `tf_30m`, `target_3r`.

Twelve starts x six versions x four markets = 288 runs. Forty-eight of them (the base) decide.

## Data, dates, costs, controls, pass line

Exactly as the trend line study (`../research_trend_line_ways_2026-12-24/README.md`; its `run.py` is loaded, not copied):
gold, silver, crude, natural gas; development = first day of data to 23 Oct 2026; sealed = 24 Oct to 23 Dec 2026, opened
only for a candidate, once; fees + slippage in, **funding not counted**; controls `flip` and `random`, 1,000 runs each; all
six development checks must pass (60 trades, net above 0 also at double cost, both halves, without the best three, beats
99 % of random and 95 % of flip, 3 of 5 neighbours above 0). Sealed: 15 trades, net above 0, ahead of 80 % of flip.

This is the fifth study on the same months (112 base runs in all), so about one start could beat 99 % of random by luck alone:
a pass is a lead, not an edge. A start with under 60 trades is "too few", neither good nor bad.

## Known before the test (not clean)

- Gold's sealed months were used once by the trend line `break` run, and were partly seen by a builder test of a candle rule.
- During the build, zones and events per day were counted on repo gold (to October) and four trade stories were opened to check the
  drawing; they showed one win and three losses. No total was printed and no setting was changed after it.
- Trend lines, levels, structure and candles all failed with the same exits, so the starting guess is "no edge".

## Result (24 Dec 2026, T40, script unchanged, code 9ffa425b): no zone start holds up

Of 48 base runs one passed every development check: silver, `equal_hl.break` (115 trades, +22.42 R net, beats 99.9 % of random and
99.3 % of flip). Its one sealed run (24 Oct to 23 Dec) FAILED: 25 trades, 24 % won, -8.49 R net, ahead of 5.6 % of flip (80 needed).
About one lucky pass in 48 was expected before the test, so this is what luck looks like. All others failed in development.
Silver's sealed months are now used for `equal_hl.break`. Full table: `results/report_dev.md`. Nothing is tuned on these months.
