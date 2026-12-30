---
name: trade-story
description: Story view (doc 89, 19 Nov 2026): one strategy trade told on the chart from its engine's story(); all 5 strategies, note box (decisions record) and app entry points (Alerts history, Strategies page, Your decisions) done 20 Nov
metadata:
  type: project
---

The owner wants every strategy trade explained on the chart: proper trendline through its swings, the break candle,
an SL that says what it is (structure / fixed), the SL path, replay, so anyone can learn from it.

Built 19 Nov:
- `alerts/trend200.story(P, x)`, served at viewer `/api/story?id=<card id>`;
- `viewer/static/story.js` (its own `#storyfg` canvas, panel `#storypanel`, `?story=` link, opens in liveTick);
- card "Show on chart" for trend200 → `?mode=live&story=…` (`STORY_KINDS` in alerts/__main__.py);
- replay frames by candle count after loadDay's fitContent.

**Why:** owner: "trade is story and our chart … must make any one to understand and play around and learn".
**How to apply:**
- New strategy stories: give the engine a `story()` in the same shape and add it to STORY_KINDS.
- Labels must never overlap.
- Check desktop, phone, dark, light, and a real tap on each step.

Related: [[alert-cards-rule]], [[feedback-click-jumps-to-candle]].

27 Dec 2026, owner on multi-leg trades: a Story of NIFTY candles alone is not clear. He must understand the trade without
asking Claude: how each leg moves, earns, loses, closes and enters again, played candle by candle on any timeframe.
Mockup 131 (`docs/AiBot/TradeGenomeSentinel/mockups/131_multi_leg_story/`) puts the candles, each leg and the money on one
clock, with one plain sentence for now and next; BUILT 27 Dec for option legs. Only the rule's own steps are numbered.
Where it goes (told him 27 Dec; 16:25 IST "Ok I will go with your plan … back where we left on builder work"): the builder's Story page, fed by Sentinel's builder story job; not Sentinel's chart Story.
Built as `strategies/legs_play.py` (Sentinel) + `resources/js/story-player.js` (page); detail SB-5 §4. A sticky bar needs `main` with `overflow-x: clip`, `hidden` breaks it. Option prices are stored seconds into a minute: compare them with the clock by whole minutes.
30 Dec 2026 (owner: "The story is not upto mark … Not clear where legs close still open"): an OPEN trade's legs come from position.run with the open leg priced as an "exit" at the last look; legs_play must drop that part (else the chart said "0 legs open"). Every legs Story now ends with a "Now: the trade is still open" step (open / closed / waiting legs and the total), says the wait after a stop and a missed re-entry; the chart's panel shows these play steps (legs_rows._steps), not ir_eval's generic "Leg stop". Replay of an NSE story starts on the day's first candles (09:40 − 8 × 5M was 09:00: empty chart).
Same day: a Story made at the close can miss the last minute and keep saying "open"; sentinel@stories now remakes a closed trade each minute until it says the end. A Replay that reaches the end of a still-open trade switches to Live (owner: "must move to live status and continue").
A closed paper trade's Story is told with the paper record's own fills (legs_play.adopt); the recompute alone can differ by a few rupees.
30 Dec 2026 (owner: "I am seeing each trade why it fails … main thing that is chart is in small area"): a chart rule's trade Story opens on its END: result first, chart as the main thing, why it ended under it, each fact once; Replay plays from the entry. Nothing may cover the candles: the "‹ Story" button lives in the corner under the price axis on every chart. Owner, same evening: "Chart we need full page as we have sentinel": no site header, menu or margins on this page, one thin line only; what stands below the chart is a pull-up sheet that pushes the chart and never covers it. With option legs the candles come first too: on a phone one leg row at a time, picked from chips with each leg's money. Raising STORY_VERSION needs a restart of the charts (they read `sentinel:story:` keys with the version they started with).
Play at today's last candle replays the story from its start; reaching today's last candle it switches to Live (30 Dec, natgas FVG).
