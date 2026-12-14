---
name: chart-story-doc102
description: "1 Dec 2026: doc 102 chart story LIVE for all 5 strategies — five phases, numbered marks on candles, NOW sentence, only actions ring; Trading chip; Analysis Stories tab; 10 Dec header switch + Replay links; owner 10 Dec: no extra learning marks"
metadata:
  type: project
---

Doc 102 (owner-approved mockup 102): every strategy's setup is a story FORMING → SETUP → PENDING → ENTERED → ENDED. FVG builds its phases in
alerts/ngfvg.py (_phases); EMA5, near misses, EMA buy, F1 via alerts/story_phases.apply (wraps ema5.story and trend200.story).
Story view: phase bar, NOW line, steps by phase (silent / 🔔), numbered marks only on their candles, levels from source to end candle,
signpost when scrolled away, Replay plays from before step 1. Trading: coach chip (setups.chip → phase/now/story), phone peek line.
Analysis: ?view=analysis&tab=stories → /api/stories sections per engine. Links: ?story=<card id>.

**Why:** owner: "chart must tell the story — where it starts, why, when nullified; simple, never flooded."
**How to apply:** a new strategy must return a story whose numbered steps pass test_sentinel_story_phases / the FVG contract tests
before going live; its card id = "<engine>|<key>" = its coach key. Related: [[fvg-a2-void]], [[feedback-viewer-restart-replay]], [[trade-story]].

**1 Dec additions:** Telegram story links carry `&step_at=<ms>` and land on that step; Lens weekly review picks 3 stories (latest win, latest loss, a VOID/skip) with links. Owner's view: the story is learning only if reviewed weekly; judge after a month (mistakes, Left/Took, notes).

**Tap a candle (1 Dec, owner):** the candle card lists every story with a numbered step on that candle (near misses "⚪ not a setup"); a tap opens the story on that step. Data: `/api/stories/steps` (story_phases.candle_steps); rule shared with app.js candleStories. No marks are added to the chart for it (owner: keep the chart clean).

6 Dec 2026: RSI 52/32 NIFTY options joined (doc 104 §3) — phases SETUP → ENTERED → ENDED, a step per day held, and story.js
optional options parts (bet, result, legs, money/RSI charts, words, step `when`/`facts`, `no_bells` for backtest). Related: [[rsi-5232-nifty]].

**Every trade, any age (6 Dec 2026, owner "every trade or number must open in story"):** `<engine>|entry|<entry ms>` tells an old paper or backtest trade from database minutes (server `_story_entry`, doc 102 §3b); the Strategies page makes every number a tap to its trades and every row a story link, with ‹ Prev / Next › / ↩ List in the story (doc 49). New engines must support the entry id.

**10 Dec 2026 (mockup 108 C, owner-approved):** header switch 🔬 Analysis · 📖 Story · 🎯 Trading; every story link opens in Replay with Play visible (also `mode=live`); live strip, deck, other markets' cards and the Alert/Size bar hidden in Story; ● Live in the story wins over a Replay day still loading. Doc 102 §6. DEPLOYED 10 Dec 17:03 IST (merge 17af77d1); static-only change, no viewer restart needed (server.py reads static files per request).
**Owner 10 Dec 17:00 IST (corrects 15:24): NO extra learning marks.** Keep only today's numbered steps of the strategy (entry, exit, …), chart always clear, each trade a simple story a layman understands. **How to apply:** don't add analysis marks, panels or reports to the Story view; learning marks / mockup 108 A/B are dropped.

**Owner 10 Dec 14:09 IST: "forming to TP / SL … why TP or SL happened … I like the step listing."** Built 14 Dec: under the
last (ENDED) step a "Why it hit the SL / reached its exit" box (path, news, bigger trend, the strategy's record), no chart
marks (doc 102 §7, `viewer/story_why.py`). **How to apply:** answers go into the step list, never as new chart marks.
