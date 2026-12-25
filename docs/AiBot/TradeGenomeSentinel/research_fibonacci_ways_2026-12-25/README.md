# Fibonacci pullbacks and their targets, side by side (TODO FB-4)

Pre-registration, written and committed **before any result was read** (25 Dec 2026). Owner: "Yes, build it", plan step
"side-by-side test after costs". Experiment only (doc 81): nothing in Sentinel reads this folder, nothing goes on paper or live.

## What is tested

Ten starts, builder block `zone` with `zone` = `fib` (Mark Library `marks/zones.py`), each named `what.target`: `bounce` and `sweep`, each
with four targets (`2r`, `move_end` = the end of the last move, `move_127` = 127.2 % of it, `move_162` = 161.8 %), and `retest.2r`,
`break.2r` (those trade against the move, so only an R target fits). Price's first comeback only.

**Base version, the only one that can pass** (same for all ten): 50 to 61.8 % given back, swing 5; 15M; Monday to Friday, all hours, at
most 3 trades a day one after another; in at the close; stop at the zone's far edge, at least 1 ATR(14) away; no other exit (the engine
closes after 3 days).

**Neighbours**, one change each, never picked as the winner: `part_38_50`, `part_62_79`, `swing_3`, `swing_8`, `stop_1_5atr`.

Ten starts x six versions x four markets = 240 runs. Forty of them (the base) decide.

## Data, dates, costs, controls, pass line

Exactly as the trend line study (`../research_trend_line_ways_2026-12-24/README.md`; its `run.py` is loaded, not copied):
gold, silver, crude, natural gas; development = first day of data to 23 Oct 2026; sealed = 24 Oct to 23 Dec 2026, opened
only for a candidate, once; fees + slippage in, **funding not counted**; controls `flip` and `random`, 1,000 runs each; all
six development checks must pass (60 trades, net above 0 also at double cost, both halves, without the best three, beats
99 % of random and 95 % of flip, 3 of 5 neighbours above 0). Sealed: 15 trades, net above 0, ahead of 80 % of flip.

This is the seventh study on the same months (184 base runs in all), so one or two starts could beat 99 % of random by luck alone: a pass
is a lead, not an edge. The four targets of one start share their entries, so they are not four independent tests. A start with
under 60 trades is "too few", neither good nor bad; on repo gold a comeback that turns is seen about every second day.

## Known before the test (not clean)

- Sealed months already used once: gold (trend line `break`), silver (`equal_hl.break`), crude (`supply_demand.break`). A candidate on
  those markets is judged on months seen once for another rule; the report must say so.
- During the build, zones and events per day were counted on repo gold (to October), and four trade stories were opened to check the
  drawing: three stops (two of them the same entry with another target) and one target. No total was printed and no setting was changed
  after it. The rule "a comeback already over when the move is known does not count" was fixed from a hand-made path, before the stories.
- Every price action piece so far failed with the same exits, so the starting guess is "no edge".

## Result (25 Dec 2026, T40, script unchanged, code 2d9dd253): no start holds up

Of 40 base runs none passed every development check, so no sealed run was made. Nearest miss: crude `retest.2r` (38 trades, 47.4 % won,
+14.18 R net, random 99.7, flip 96.8), which failed only the 60 trades: "too few", neither good nor bad. Its sealed months were already
used once (`supply_demand.break`), so only new data can judge it. Gold `sweep` was above 0 with all four targets (best +8.1 R, 38 trades)
but failed. Bounce lost on gold, silver and crude. Full table: `results/report_dev.md`. Nothing is tuned on these months.
