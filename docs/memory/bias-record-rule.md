---
name: bias-record-rule
description: RULE 9 Dec 2026 (doc 106): every market stores its MTF labels (market_bias_runs, runs only) and every strategy setup stores its bias (setup_biases) + card line + Strategies page tables; a record; since 28 Dec 2026 a BUILDER rule may decide with it (only-if bias_side)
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

10 Dec 2026 (owner): the grade is per strategy × market (`config/setup_grades.json`, gold + silver EMA5 so far), its
A/B/C table is dynamic on every Strategies page (tracker condition `grade`) and a grade off its backtest benchmark is
checked (health) and pushed daily by Lens (`lens/grade_watch.py`). A new recipe = owner's OK + a dated study in the
strategy's research folder. Doc 106 §6.

**28 Dec 2026 (owner: "we have bias engine and we use in sentinel, we will use that here to decide"):** builder rules may
use the bias to decide which way: Mark Library `bias` (marks/bias.py reads market_bias_runs, decides with stage_a_bias
DEFAULT), only-if block `bias_side` (with the trade / buy / sell; WAIT = no trade). Live engines stay as they are.
`bias_record.sync` now also fills runs OLDER than the first stored one from the chart's rows (30M was stored only from
late Oct for silver / crude / natgas, from late Nov for NIFTY): after the next viewer restart every market has the whole
history. Real check 28 Dec: gold's bias is WAIT about 75 % of the time (no strict majority of 4H / 1H / 30M / 15M).


29 Dec 2026 (bias-tfs-1): builder rules may choose which stored timeframes vote (usual four / above the chart / a named set such as Daily only), majority or all, and "with" or "not against" (WAIT passes). Read through `marks/bias.decide_at`, decided by `setups/stage_a_bias.decide`; Sentinel's own bias and stored labels are unchanged. Owner: "let's video decide or need person".
