---
name: trend-lines-library
description: "24 Dec 2026: trend lines = ONE Mark Library piece used everywhere (four ways: break, retest, bounce, direction); to-do PA-1 to PA-10 in TODO"
metadata:
  type: project
---
Owner 24 Dec 2026: trend lines first, then the rest of price action; "these trend line must be used by every where in the
project"; done one item at a time from the TODO list PA-1 … PA-10 (docs/TODO.md, 24 Dec). His own chart example (sell a
break below a rising line, under the EMA 200) is only an example, not a rule: every setting is the user's choice.

- Calculator: `marks/structure.swing_points` and `trend_lines` (settings in `config/marks.json › trendline`). Causal: a
  swing counts once confirmed, a line is never redrawn (prefix test in `test_sentinel_trend_lines.py`).
- Trend line swings accept equal neighbours (`equal=True`): candles open at the last close, so with strict swings a line
  over candle bodies never forms. The builder's older swing steps stay strict (same answers as before).
- Builder (24 Dec, all markets): start `trend_line` (what: break | retest | bounce), check `trend_line_side`, stop `at: line` or
  `swing`. One card `builder-price.blade.php`, words in the vocabulary. Starting swing size 5 = owner's pick ("Go with B").
- Story (PA-5): `ir_eval._trend_line_story` draws the library's line, one point a candle, touches as numbered steps; the viewer computes nothing.
  `story.js` is bundled into the builder's story page: `npm run build` after every pull that changes it.
  Stories are kept a day: raise `config/strategy_stages.json › trade_story.version` whenever a story is drawn or told differently.
- A stop at the line can sit a tick away right after a break, so costs eat the risk (first gold test: 122 trades, ₹23,378 of
  the ₹21,378 loss were costs). Stops at the line / swing therefore start with a smallest distance, `min_atr` 1 (24 Dec).
- Rules read `warmup_periods` (2) × `max_age` (192) candles back: on real gold no event differs from a run over all history.
- Side-by-side test (PA-6, 24 Dec, pre-registered, branch `claude/project-thread-m5vk0h` + `exp/trend-line-ways`): break, retest and
  bounce on gold, silver, crude, natgas; NONE passes on its own. Gold break +42.5R in development, −5.54R sealed. Smaller swings (3) and
  the stop at the line did worse on gold than swing 5 with the stop at the last swing. 24 Oct – 23 Dec 2026 is used up for gold break.
- Live EMA200 trendline F1 (PA-9, 24 Dec): on the library's lines it does clearly worse on repo gold (own +33.2R in 88 trades;
  flat swing 2 +17.0R; builder settings +1.0R) and no better on the T40's last 120 days (+444 / +410 / +108 pts), so it keeps its own line unless the owner says otherwise in words.
- Levels, the next piece (24 Dec): `marks/structure.level_events` = one calculator for closes past / comes back / false break / bounce at the
  marks that already exist (session, lvl, open, round). Built on it 24 Dec (owner "Yes, build it"): block `level`, engine `ir_eval.b_level`,
  card `builder-price-level`, stop `at: line` = the level (min_atr 1), story with one colour a level and an edge chip in words for a level outside the visible prices (never a wider price axis). The tap list is the same marks list as everywhere (owner 24 Dec 20:18 IST:
  "session we already have, avoid doing same work, reusability everywhere"): a missing session or level goes into its catalog, never into the card. LV-6 charts built 24 Dec: `marks/chart_levels.py` in the same `sentinel@chart-lines` job, `/api/chartlevels`, `chartlevels.js`, ⚙ Chart › Levels (off by default).
- AI drafts (PA-10): `publiclab/draft.py` PROMPT tells the AI when to use `trend_line` / `trend_line_side`; checks go in `ways`.
- Sentinel charts (PA-8, owner's yes 24 Dec 19:53 IST): `marks/lines_job.py` = job `sentinel@chart-lines` writes `storage/bot-sentinel/chart-lines/<market>-<tf>.json`
  at each candle close; the chart only reads it (`/api/trendlines`, `viewer/static/trendlines.js`; ⚙ Chart menu, off by default). Owner's rule 24 Dec: with more than one trend line on a chart, each has a different colour. Timeframes: `config/marks.json › trendline › chart`.

**Why:** one calculator, so tests, paper, stories and charts show the same line. **How to apply:** never draw or compute a
trend line anywhere else; charts read results, they do not calculate (speed rule). Related: [[gold-trendline-research]],
[[feedback-mark-library-everywhere]].

**Trend line ways study (24 Dec 2026, exp/trend-line-ways, research_trend_line_ways_2026-12-24):** break, retest and bounce were tested on gold, silver, crude and natural gas, dev period Jan – 23 Oct. Only gold break passed the dev checks (450 trades, +42.5 R). Its one sealed run (24 Oct – 23 Dec) FAILED: 83 trades, −5.54 R, beats flip 21.4 %. So no trend line way has proven an edge yet; the sealed months of gold break are now used.

**Level ways study (LV-5, 24 Dec 2026, `exp/level-ways`):** close past, comeback, false break and bounce at the previous day's and today's Asian high / low, 15M, on gold, silver, crude and natural gas, Jan – 23 Oct: none passed on any market; the false break, the one videos like most, was the worst or near it everywhere (−31 to −55 R). A level alone is no edge. Sealed months (24 Oct – 23 Dec) were not opened for levels.

**Market structure (24 Dec 2026):** `marks/structure.structure_events` = turn (CHoCH), continue (BOS / MSS), each also with a comeback; same rules as the charts' labels (`state/structure.py` + `label_break`; parity test at swing 2), builder default swing 5. Owner "Yes, build it" 24 Dec 21:20 IST: in the builder on every market (Start → Price action → Structure, blocks `structure` / `structure_side`, stop at the broken high or low, story). ST-5 (24 Dec): none of the four ways passes on gold, silver, crude or natural gas; the near misses (silver turn, natural gas continue + comeback) are not to be tuned on the same months.
**Test data must look like the database (24 Dec 2026):** `bench.load_minutes` gives Decimal prices; float test data hid a JSON error that only showed on the T40. Use Decimal minutes in tests of anything that stores or serves library values.

**What "trend" means in market structure (24 Dec 2026):** breaks set it, not the look of the swings, exactly as the charts' BOS / CHoCH / MSS labels (same code, tested at swing 2, 5 and 10). One close past the last swing against the trend is only a first turn (CHoCH); a second one the same way confirms the new trend (MSS). If price closes the old way first, the old trend goes on and that candle is a "continues" (BOS, failed CHoCH; about a quarter of them on gold 15M). The story names those breaks; say it the same way in any new text.

**Candles (24 Dec 2026, owner "Yes, build it"):** the fourth price action piece, `marks/candles.py`: `shape` (the rule engine's old definitions, unchanged; changing one changes saved rules), `candle_events`, `at_price`, `last_swing`. Builder blocks `candle_shape` (start) and `candle_side` (check). The old `candle` step and `candle_colour` check stay as they are. Side by side after costs (CD-5): no shape passes on any market; do not tune on the same months.

**Zones (24 Dec 2026, owner "Yes, build it"):** the fifth price action piece, `marks/zones.py`: `zone_events(rows, kind)` for `sr_zone`, `equal_hl`, `channel` with the events bounce, retest, sweep, break; settings in `config/marks.json`. A zone keeps the edges it was made with, counts later touches, ends at the first close past it (one comeback allowed) or 192 candles after its last touch. Builder blocks `zone` (start) and `zone_side` (check), one card for every kind. **Order block and supply / demand** (owner "Yes, build it" 24 Dec 23:30 IST) are two more values of its `zone` setting: `order_block` = the charts' lq-0.5 rule on the builder's swing size (equal by test, constants read from `facts/zones.py`), `supply_demand` = 2 to 6 small candles, then a close 2 ATR away within 3 candles. They have no touches, and a bounce or sweep counts on price's first comeback only. A new kind of zone joins here, never a new card. The older liquidity pools (`state/`) are separate until a parity check. Side by side after costs (ZN-5): no start of the first three kinds holds up; silver equal highs / lows break passed development (+22.42 R) and failed its sealed run (-8.49 R). Do not tune on the same months. Order block and supply / demand (OB-3): the same; crude supply / demand break passed development (+22.29 R) and failed its sealed run (-2.89 R).

**Fibonacci pullback (25 Dec 2026, owner "Yes, build it"):** one more value of the `zone` setting, `fib`, the last price action piece. The last move = from the far end of a leg that closed past the last swing to the next confirmed swing, at least 3 ATR; the zone = the `part` given back (`38_50`, `50_62` default, `62_79`). Known only when the end swing is confirmed (5 candles later): a comeback already over by then does not count, one still going on does. A newer move, or a price past the move's end, ends it. **Targets measured from the move** (`MOVE_TARGETS`: its end, 127.2 %, 161.8 %) are target kinds `move_*`; `IrValidator::hasMove` allows them only after a pullback traded the move's way (bounce, sweep). FB-4 (25 Dec): no pullback start holds up on four markets; the whole price action list is built, and no piece alone has an edge after costs.
