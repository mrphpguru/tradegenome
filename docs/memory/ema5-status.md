---
name: ema5-status
description: "EMA5 snap-back state 2026-11-01 — rule 0.5, validation + holdout both FAIL, all gold data used; live gold signals running"
metadata:
  node_type: memory
  type: project
  originSessionId: 419c229a-8ba3-4046-8471-79ad89174fa3
  modified: 2026-11-01T10:37:51.021Z
---

Rule 0.5 (doc 47 §10.14) was agreed with the owner on 9 marked charts (39/41 decisions). Dev-data tests: no edge with any setting, exit or trend filter (§10.15–10.18).
On 2026-11-01 the owner asked for live signals anyway, to test it on the live market: `bots/tradegenome_sentinel/alerts/ema5.py` + `pass_ema5` in the alert loop, a settings panel on the gold page, Telegram heads-up / ready / result messages, and a live score in state.json `ema5`. Gold only. The alert loop and viewer-xau were restarted that day. Same day: a "past setups on the chart" overlay (last N days, `/api/alerts/ema5/past`, `ema5.past`, markers + position boxes + list with candle-by-candle story; doc 34). Over the weekend the live 3M chart holds no candles, so past setups open in Replay.

2026-11-01 later: flip / conflict studies (tg-ema5 REPORT_FLIP_2026-11-01.md §1–8): never flip into a buy; no conflict rule robust. Owner-approved pre-registered VALIDATION run, sells only gap 1 10/10: FAIL (108 trades, −$11.58, PF 0.95). Validation is now USED once for EMA5.

Same day: candle stop study (§10): setup-high+1 stop beats fixed 10 everywhere. Owner said "first go with A" → pre-registered HOLDOUT run (§11), sells only · gap 1 · setup-high+1 stop · target 10: FAIL (106 trades, 52.8 % won, −$33.24, PF 0.86; 1R secondary +$10.84). ALL gold data (dev, validation, holdout) is now used for EMA5; further evidence can only come from forward (live) data. Then rule 0.6 (47 §10.19: sells only · gap 1 · setup high+1 stop · 1R target) built in the live engine and gold switched to it 2026-11-01. New `/strategies` page on the viewer (doc 49; strategies/registry.json + tracker.py + baselines/) compares backtest (live engine on stored history) vs paper (recordings after 10 Oct) vs real (journal auto-link ±6 min), with health checks. Crude oil = planned market slot only.

**Why:** the owner wants live evidence after the backtest showed no edge.
**How to apply:** main work committed in 3089188; tg-ema5 0.5 scripts and results are on exp/ema5-snapback (1025899). Check the live score before suggesting any change to the rule. Related: [[struct-exp-15m-status]]
