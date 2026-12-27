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
clock, with one plain sentence for now and next; waits for his yes. Only the rule's own steps are numbered.
Where it goes (told him 27 Dec, he has not said build): the builder's Story page, fed by Sentinel's builder story job; not Sentinel's chart Story.
