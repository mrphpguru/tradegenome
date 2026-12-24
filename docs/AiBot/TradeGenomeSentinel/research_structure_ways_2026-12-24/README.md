# Market structure: continues, turns, each with a comeback, side by side (TODO ST-5)

Pre-registration, written and committed **before any result was read** (24 Dec 2026). Owner: "Yes, build it", plan step
"side-by-side test after costs". Experiment only (doc 81): nothing in Sentinel reads this folder, nothing goes on paper or live.

## What is tested

| Way | The start (Mark Library `structure_events`, builder block `structure`) |
|---|---|
| `continue` | in an up trend a 15M candle closes above the last swing high, buy; mirrored in a down trend (BOS) |
| `continue_back` | after that break price comes back to the broken high and a candle closes away again |
| `turn` | in an up trend a candle closes below the last swing low, sell; mirrored (CHoCH) |
| `turn_back` | after the turn price comes back to the broken low and a candle closes away again |

**Base version, the only one that can pass** (same for all four): swing 5 (the owner's pick for trend lines); 15M; the first
close past it counts; Monday to Friday, all hours, at most 3 trades a day one after another; in at the close; stop at the far end of the
move, at least 1 ATR(14) away; target 2 R; no other exit (the engine closes after 3 days).

**Neighbours**, one change each, never picked as the winner: `swing_2` (the charts' BOS / CHoCH labels), `swing_10`,
`tf_30m`, `target_3r`, `stop_line` (stop at the broken high or low, at least 1 ATR away).

Four ways x six versions x four markets = 96 runs. Sixteen of them (the base) decide.

## Data, dates, costs, controls, pass line

Exactly as the trend line study (`../research_trend_line_ways_2026-12-24/README.md`; its `run.py` is loaded, not copied):
gold, silver, crude, natural gas; development = first day of data to 23 Oct 2026; sealed = 24 Oct to 23 Dec 2026, opened
only for a candidate, once; fees + slippage in, **funding not counted**; controls `flip` and `random`, 1,000 runs each; all
six development checks must pass (60 trades, net above 0 also at double cost, both halves, without the best three, beats
99 % of random and 95 % of flip, 3 of 5 neighbours above 0). Sealed: 15 trades, net above 0, ahead of 80 % of flip.

With 16 base runs, about one could pass a 95 % check by luck alone, so a pass is a lead, not an edge.

## Known before the test (not clean)

- Gold's sealed months were used once by the trend line `break` run; no structure result was read there.
- During the build, single gold trades were looked at to check the story drawing (repo data to October), and events were
  counted for the warm-up check. No R result was printed.
- Trend lines (PA-6) and levels (LV-5) failed on every market with the same exits, so the starting guess is "no edge".
