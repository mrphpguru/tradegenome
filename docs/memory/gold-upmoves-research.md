---
name: gold-upmoves-research
description: 2026-11-09 study of gold up-moves (304 days 1m, 1,200 set-ups, holdout Aug-Nov) — no direction pattern; only size by hour (US session, Monday reopen)
metadata:
  type: project
---

On 2026-11-09 the owner asked whether gold's up-moves follow a pattern the rules miss, after the 9 Nov 06:00 IST rally.

**Study:** `docs/AiBot/TradeGenomeSentinel/research_gold_upmoves_2026-11-09/`. It covers:
- time of day and weekday
- 100 triggers: breakout, V-turn, impulse, fade, EMA stretch
- 1,200 SL/target set-ups ranked on Jan–Jul, with a holdout of Aug–Nov 8
- the Monday reopen

**Result:**
- No set-up survives, and up and down moves are equally common.
- The only real pattern is size. The US session (17–21 IST) and the Monday reopen (03:30 IST summer / 04:30 winter) move 2–3× more than quiet hours.
- The direction of the Monday reopen is a coin flip.

**Why:** the owner's impression of "it always goes up" comes from remembering the rallies that were missed.

**How to apply:** don't propose a long "catch the up-move" rule without new data. The size pattern could become a busy-hour SL or warning aid, but only if the owner decides. The research venv lives in the scratchpad, not `bots/.venv`.
