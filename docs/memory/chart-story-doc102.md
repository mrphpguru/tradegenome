---
name: chart-story-doc102
description: "1 Dec 2026: doc 102 chart story LIVE for all 5 strategies — five phases, numbered marks on candles, NOW sentence, only actions ring; Trading chip; Analysis Stories tab"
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
