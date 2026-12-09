---
name: bias-record-rule
description: RULE 9 Dec 2026 (doc 106): every market stores its MTF labels (market_bias_runs, runs only) and every strategy setup stores its bias (setup_biases) + card line + Strategies page tables; a record, never a filter
metadata:
  type: feedback
---

Owner, 9 Dec 2026: "we must record the bias in detail … for every market, every instrument and every strategy … database
optimisation is important … it is a rule now."

- Chart jobs sync `market_bias_runs` (one row per label/volatility change, 1D–5M) from their own regime rows; first sync
  backfills the chart's whole history.
- Every strategy's ready card saves `setup_biases` and shows `🧭 Bias SHORT 3/4 · with the sell · 4H down · 1H down`.
- Every strategy's registry `conditions` include `bias`, `bias_4h`, `bias_1d`, `vol_1h` (Strategies page tables:
  backtest vs paper vs real).

**Why:** EMA5 gold's backtest split sharply by the bias (with +$124 on 68 trades, against −$25 on 85) but nothing was
stored to check it on paper and real trades.
**How to apply:** a new strategy = add its engine to `alerts/__main__.py BIAS_KINDS` and the four conditions to its
registry entry; a new market syncs by itself (check `/api/live/status` bias_sync). Never filter on it without a new
version (doc 81). Doc 106. Related: [[session-analysis-rule]], [[mtf-bias-doc72]], [[strategy-lifecycle]].
