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


---

# Answer — V3 DONE (shipped, commit 9e5dfd8). 30 Validation tests green.

## Scope ✅
1. `CallScorer` (pure, implements `Contracts\CallScorer`) — `Services/CallScorer.php`.
2. Validation-owned `CandleRegimeClassifier` — `Services/CandleRegimeClassifier.php`.
3. `CallOutcome` generation — via `CallScoringService` (the InfluencerCall → gateway → outcome path).

## Rules — all honored
1. **DatasetGateway is the only market-data source** — only `CallScoringService` does I/O, via the
   gateway facade; enforced by both boundary guards (green with V3 present).
2–4. **No** validation_runs / validation_metrics / scorecard tables created.
5. **No strategy evaluation logic** (Mode A `StrategyEvaluator` is still just a V1 interface).
6. **Dataset Context untouched.**

## Scoring — direction-aware, deadband 0.1%
bull wins on a rise, bear on a fall → Outcome `correct | incorrect | flat | pending` (pending when no
forward data). `CallOutcome` produces: **outcome**, **return_pct** (`retClose`), **mfe**, **mae**
(direction-aware: favorable ≥0 / adverse ≤0), **holding_bars**, **regime**.

## Regime — Validation-owned
Candle-based (`|net|≥0.5%`→trending, `range≥1.5%`→volatile, `≤0.4%`→low-vol, else range-bound).
No MD-3 dependency, no shared kernel (duplicated thresholds by design).

## Configurable scoring window ✅ (the suggestion — implemented)
`CallScoringService::scoreCall(InfluencerCall $call, int $windowDays, ?Granularity $granularity = null)`
takes any day count; `ScoringHorizon` enum offers presets **1d / 3d / 5d / 10d** and the int param is
the **Custom** path. Tested: a 1-day window scores only the call-day bar; a 5-day window scores the
whole horizon. (Granularity is also a parameter — pass a finer one for intraday-scalp calls.)

## Risks (also in the chat presentation)
Default granularity is D1 (intraday calls need a finer granularity passed + that data ingested);
`priceAt` = first-bar open, not the stated `entry_zone`; MCX continuous-contract set is hardcoded
(CRUDEOIL/NATURALGAS); no SupportedInstruments gate in the scorer yet (unsupported → pending).

**Not proceeding to V4** (MetricsCalculator + RegimeMetrics + ValidationScorecard) until approved.