V3 approved.

Proceed with V4 only.

Scope:

1. MetricsCalculator
2. RegimeMetrics
3. ValidationScorecard

Inputs:

* CallOutcome[]
* Regime
* MetricBasis

Outputs:

* ValidationMetrics
* RegimeMetrics
* ValidationScore

Rules:

1. No validation_runs tables yet.
2. No strategy evaluation.
3. No replay.
4. No backtesting.
5. No UI.
6. No score persistence.
7. ValidationScore remains derive-on-read.

Metrics required:

* sample
* winRate
* expectancy
* profitFactor
* avgWin
* avgLoss
* maxDrawdown
* confidenceTier

Regime metrics required:

* same metrics per regime
* sample count
* confidence tier

Scorecard requirements:

* overall metrics
* by-regime metrics
* coverage summary

Additional requirements:

* confidence tier based on sample size
* handle pending outcomes correctly
* profit factor must not divide by zero
* support both R-basis and percent-basis

Stop after V4 and present:

* implementation summary
* formulas used
* confidence-tier logic
* test results
* risks discovered

Do not proceed to V5.
Important Note

After V4, pause.

Do not immediately jump to V5.

Because after V4 you will have enough to generate your first real report:

Influencer:
ABC Trader

Calls: 127

Win Rate: 54%

Profit Factor: 1.21

Trending:
64%

Range:
38%

Confidence:
Medium

That is the first moment TradeGenome can demonstrate its core value proposition.

So V4 is not just another phase.