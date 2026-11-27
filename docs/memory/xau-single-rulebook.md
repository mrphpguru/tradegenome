---
name: xau-single-rulebook
description: "XAU bot must have ONE canonical rulebook (price points, no pips) used by every module; no per-phase rule variants"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 07c42eaa-03e2-4872-b85b-ad953aa16249
  modified: 2026-10-11T06:05:30.728Z
---

The XAU-USDT Senior EMA Coach must follow a single canonical trading rulebook
(docs/AiBot/img/Trading Rulebook and Bot Settings Dashboard.png, 2026-10-11) in every module —
live coach, Trade Simulator, Ladder Backtest, reports. Any rule change must flow through the whole
project; no "Phase 1 rules vs Phase 2 rules". Distances are price points (10.00 SL, +5/+10/+15
milestones, room 10.00), never pips. CoinDCX: quantity 1 = 1 troy oz, USDTINR fixed 102 (API).

**Why:** a pip-size mismatch (0.01 vs world 0.10) made Phase 1 stops 10x too tight and silently
diverged from the ladder; the user said "rules must be followed in all ... this is must follow rule".

**How to apply:** never add a module-local rule constant; read the rulebook. Flag any engine that
cannot express the rulebook instead of keeping a parallel variant.
