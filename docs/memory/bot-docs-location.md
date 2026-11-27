---
name: bot-docs-location
description: "All XAU bot / Senior EMA Coach documentation must live in docs/AiBot/, not docs/ root"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 07c42eaa-03e2-4872-b85b-ad953aa16249
  modified: 2026-10-09T19:13:03.027Z
---

All bot-related documentation (XAU bot, Senior EMA Coach roadmap, phase docs) goes in `docs/AiBot/`, never the `docs/` root. The roadmap is `docs/AiBot/SENIOR_EMA_COACH_ROADMAP.md` (source of truth for coach phases; one phase at a time, stop for approval after each).

**Why:** The owner keeps bot docs separate from the TradeGenome product docs in `docs/`.

**How to apply:** When creating or updating any bot doc, write it under `docs/AiBot/`, even if an instruction names a `docs/...` path. See [[senior-ema-coach-roadmap]].
