V2 approved.

Proceed with V3 only.

Scope:

1. CallScorer implementation
2. Validation-owned RegimeClassifier
3. CallOutcome generation

Use Mode B only.

Inputs:

* InfluencerCall
* DatasetGateway candles

Outputs:

* CallOutcome

Rules:

1. DatasetGateway is the only market-data source.
2. Do not create validation_runs tables yet.
3. Do not create validation_metrics tables yet.
4. Do not create scorecards yet.
5. Do not create strategy evaluation logic.
6. Do not touch Dataset Context.

Scoring requirements:

* Direction aware (bull/bear)

* Outcome:
  correct
  incorrect
  flat
  pending

* Use existing deadband rule from design.

Regime requirements:

* Validation-owned classifier
* No dependency on MD-3 RegimeClassifier
* No shared kernel extraction

CallOutcome should produce:

* outcome
* return_pct
* mfe
* mae
* holding_bars
* regime

Stop after V3 and present:

* implementation summary
* scoring logic
* regime logic
* test results
* risks discovered

Do not proceed to V4.


One Additional Suggestion

make the scoring window configurable.

Example:

1 Day
3 Days
5 Days
10 Days
Custom

because influencer calls differ:

Intraday scalp
Swing trade
Positional trade

If V3 hardcodes one evaluation horizon, you'll revisit it later.