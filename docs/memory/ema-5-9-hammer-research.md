---
name: ema-5-9-hammer-research
description: "29 Nov: EMA 5/9 cross hammer (1M/3M/5M scalp) — no edge on 6 markets, 596 configs; ARCHIVED 29 Nov, owner will come back to it"
metadata:
  type: project
---

EMA 5/9 cross + hammer whose body touches an EMA within 7 candles, entry next open, exit on a close beyond either EMA, 1:2
target. Branch `exp/ema-5-9-hammer`, worktree `~/sentinel/tg-ema-5-9-hammer` (T40), folder
`research_ema_5_9_hammer_2026-11-29` (REPORT.md, PREREGISTRATION.md committed first).

Result (development only, 29 Nov 2026): rule 0.1 fails on all 18 market × TF cells; 596 configurations, none passes.
Before fees the setup is a coin flip (5,914 trades, every feature bucket ≈ 0 ATR). Gold 3M net PF 1.11 is a timeframe
island (4M gross PF 0.84) carried by 3 trades. Validation/holdout not opened.

**Why:** the hammer at the EMA closes at the EMA, so the EMA exit fires within one candle; fees then dominate.
**How to apply:** don't re-test 1–5M EMA-cross pullback scalps on CoinDCX without a fresh angle; a v0.2 would be a new
plan (15M 5/9 trend + 3M/5M hammer entry, hard stop, risk ≥ 4 × cost). ARCHIVED 29 Nov 2026 (owner: "we will come back to test again"); if later deleted,
move its doc 81 §7 line to Deleted and remove this memory. Related: [[feedback-experiment-isolation-deletion]], [[feedback-research-pattern]].
