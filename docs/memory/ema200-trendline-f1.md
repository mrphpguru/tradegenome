---
name: ema200-trendline-f1
description: "EMA200 trendline F1 live in Sentinel since 9 Nov 2026 17:29 IST (engine trend200, doc 67); committed a5f1e81f with two wallets + setup tag"
metadata:
  node_type: memory
  type: project
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-09T10:36:23.245Z
---

Owner asked 9 Nov 2026 to make F1 (gold 15M flat line + whole line on EMA200 side + strong break ≥1 ATR from EMA20, step mgmt, see [[gold-trendline-research]]) a full Sentinel strategy: backtest, paper/forward, sometimes real.

Committed a5f1e81f (together with docs 65 two wallets and 66 setup tag, which F1 builds on):
- alerts/trend200.py (engine, Python port of lab_engine.js; parity exact: 102 trades +48.8R), pass_trend200 in alerts/__main__.py (ready/filled/1R/2R/3R/result/no trade; Left/Took on ready).
- registry id `ema200-trendline` v F1, baseline strategies/baselines/ema200-trendline_F1_xau.json (paper = after 2026-11-09).
- Hooks: decisions KEYS/ASK, setup_tag choice, /setups word f1, protect setups, status/now, trail/live TRAIL_RULES (style A follows F1 trail_stop), news rule_stops, trail replay, strategies.js links.
- tests/test_sentinel_trend200.py (9) + setup_tag test list updated; 268 targeted tests green.
- docs/AiBot/TradeGenomeSentinel/67_EMA200_TRENDLINE_F1.md.

**Why:** jobs restarted 9 Nov 17:29 IST; alerts state xau trend200 has no error, paper counts from then.
**How to apply:** judge paper at 30 closed trades on the Strategies page. Rule numbers are frozen; a change = new version.
