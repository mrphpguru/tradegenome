# Level: closes past, comes back, false break, bounce, side by side (TODO LV-5)

Pre-registration, written and committed **before any result was read** (24 Dec 2026). Owner: "Yes, build it", plan step
"side-by-side test after costs". Experiment only (doc 81): nothing in Sentinel reads this folder, nothing goes on paper or live.

## What is tested

| Way | The start (Mark Library `level_events`, builder block `level`) |
|---|---|
| `break` | a 15M candle closes past the level |
| `retest` | after that break price comes back to the level and a candle closes away again |
| `sweep` | a false break: the candle goes past the level and closes back inside |
| `bounce` | price touches the level, does not go past it, and a candle closes away |

**Base version, the only one that can pass** (same for all four): levels = the previous trading day's high / low and today's
Asian / Tokyo high / low once it has ended (the levels of the approved picture); 15M, first close; Monday to Friday, all
hours, at most 3 trades a day one after another; in at the close; stop at the far end of the move, at least 1 ATR(14)
away; target 2 R; no other exit (the engine closes after 3 days).

**Neighbours**, one change each, never picked as the winner: `day_only` (previous day only), `more_levels` (plus previous
week and today's London), `tf_30m`, `target_3r`, `stop_line` (stop at the level, at least 1 ATR away).

Four ways × six versions × four markets = 96 runs. Sixteen of them (the base) decide.

## Data, dates, costs, controls, pass line

Exactly as the trend line study (`../research_trend_line_ways_2026-12-24/README.md`; its `run.py` is loaded, not copied):
gold, silver, crude, natural gas; development = first day of data to 23 Oct 2026; sealed = 24 Oct to 23 Dec 2026, opened
only for a candidate, once; fees + slippage in, **funding not counted**; controls `flip` and `random`, 1,000 runs each; all
six development checks must pass (60 trades, net above 0 also at double cost, both halves, without the best three, beats
99 % of random and 95 % of flip, 3 of 5 neighbours above 0). Sealed: 15 trades, net above 0, ahead of 80 % of flip.

With 16 base runs, about one could pass a 95 % check by luck alone, so a pass is a lead, not an edge.

## Known before the test (not clean)

- Gold's sealed months were used once by the trend line `break` run; no level result was read there.
- During the build, single gold trades of `sweep`, `retest` and `bounce` were looked at to check the drawing (repo data to
  October), and one speed run counted trades (no result printed).
- Older studies: Asia sweep FVG on gold passed on 5M only; previous day and Asia levels are the most common ones in videos.
