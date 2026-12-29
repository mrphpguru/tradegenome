---
name: room-and-liquidity-levels
description: 29 Dec 2026 room-1 check (room to the next level before the target) and liq-1 (Sentinel's liquidity levels in the Mark Library)
metadata:
  type: project
---
Built 29 Dec 2026 in the work copy (owner: "Yes and I like the idea of Sentinel's liquidity levels can be added the same way. Implement it in share lib and in builder").

- `room_to_level` (only-if): at the fill, the nearest ticked level beyond the entry in the trade's way must be ≥ the target's R (or `min_r`); engine `ir_eval.room_check`, story line "room 2.9R to … needed 2R".
- `liq:<all|1h|4h|pools|pd>` items = Sentinel's own lq facts (`marks/liquidity.py` wraps `facts/liquidity.py` via `instrument/pipeline.facts` with the market profile + calendar); markets with a Sentinel profile only (xau, xag, cl, ng/natgas, btc, eth, nifty). Never a second copy of the liquidity rules.
- Builder: check rows now open a level list from the pill (MarkCatalog::roomOptions for room, ::options otherwise).

**Why:** video 85 "skip if 2R can't be reached before a higher-timeframe level"; owner wants it for any R and with Sentinel's levels.

**How to apply:** any "room before the next level / liquidity" need reads these; add new level sources to room_levels in ir_eval and to MarkCatalog, never a private list. Related [[volume-library]], [[feedback-mark-library-everywhere]].
