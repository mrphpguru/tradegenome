---
name: feedback-design-for-space-not-device
description: "RULE: design for space, never for a device; chart page = grid of panes (multi-chart like TradingView); doc 90 rule"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 134b77c5-3f17-4c9d-b5b3-c9dd0460ccaa
  modified: 2026-11-20T03:15:54.255Z
---

Never design a layout per device (laptop / 32 inch / TV). Owner, 20 Nov 2026: "suppose in future I buy a 65 inch then again redesign" — must never be needed. Rule in docs/AiBot/TradeGenomeSentinel/90_SCREEN_AND_LAYOUT_RULE.md (R1–R13): panes look by their own size (container queries: compact <760 = phone-style compact look, regular, wide ≥1600), page never scrolls, candles keep 18 px ([[feedback-chart-big-candles]]), one text-size setting, multi-chart layouts 1/2/3/4/6/8 offered only if panes stay ≥480×300, pane links + saved layouts, Wall = saved layout, screenshot gate at 400/1366/2560/3840@200; R14 one stylesheet (tg.css) for the whole app, step L0 first: today the chart page (viewer/static/index.html, ~790 lines inline, 146 own colour defs), strategies.html and Laravel tg-journal.css each carry their own.

**Why:** the owner trades several instruments and wants TradingView-style split screens; mockup 90 v1–v3 wrongly designed per screen.
**How to apply:** every UI change is checked against doc 90 before design; the phone is NOT untouchable: it follows the rule like every screen (it is the compact pane; keep its compactness, change it when the rule needs). Never write "phone unchanged/untouched" (owner, 20 Nov).

31 Dec 2026, owner: "Our design always gets tested in phone laptop how it will go in tab". **Every screen or chart change is also opened at a
tablet's sizes, 768 × 1024 and 1024 × 768**, light and dark, before it is reported: S7 in `docs/DESIGN_SYSTEM.md`, `design/check.py SIZES`,
the widths in the browser journeys. A width between phone and laptop is where a control meant for the other layout is left dead (the story page's ◨).
