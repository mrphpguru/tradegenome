Mode A design approved.

Before implementing the full BacktestEngine, add an intermediate milestone:

Phase A2 — Signal Explorer.

Goal:

Validate the Strategy DSL and IndicatorEngine before trade simulation.

Deliver:

1. IndicatorEngine

   * EMA
   * SMA
   * RSI
   * VWAP
   * ATR

2. Signal Explorer

   * Evaluate entry conditions only
   * Count signals
   * Signal timestamps
   * Signal density statistics

Output example:

Strategy:
EMA Triple Trend

Instrument:
NIFTY

Window:
2025-01-01 → 2025-12-31

Signals:
842

Signals / Month:
70

First Signal:
...

Last Signal:
...

No trades.
No PnL.
No capital simulation.

Stop after IndicatorEngine + Signal Explorer.

Present:

* architecture
* tests
* performance
* signal statistics from real NIFTY data

Then review before StrategyEvaluator.
