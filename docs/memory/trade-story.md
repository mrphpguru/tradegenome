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
