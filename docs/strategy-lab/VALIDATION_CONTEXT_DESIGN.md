# Validation Context — Bounded Context Design (architecture only)

> Source: `docs/archive/backfronttest.md` (owner reply). Scope: **architecture only — no UI, no
> Blade, no Livewire, no implementation.** Dataset Context is **frozen**; Validation reads
> market data *exclusively* through `DatasetGateway`. Builds on the SSOT (Dataset Explorer)
> and the regime/confidence discipline from MD-3 Phase 4D.

## 0. Why this context is the product

A replay engine and a backtest engine are *tools*. The **validation engine is the product**:
it turns strategies and influencer calls into evidence —

> *"@OptionGuru made 127 calls. Win rate 54%. Profit factor 1.21. Strong in trending regimes,
> weak in ranging."*

Validation answers one question, with statistical honesty: **does this strategy / influencer
have an edge — out of sample, by regime, with enough samples to believe it?**

It supports **two input modes** that share one metrics + scoring spine:

| Mode | Input | How it's validated | Ships |
|---|---|---|---|
| **A · Codified strategy** | a rule set (entries/exits/risk) | run over historical candles → trade ledger | second (heavier) |
| **B · Influencer calls** | dated public calls | score each by forward outcome | **first** (the "127 calls" example) |

## 1. Ownership & boundaries (the load-bearing rules)

```
   Dataset      owns  market data (candles, OI, chains) — behind DatasetGateway
   Validation   owns  strategy logic · metrics · scoring · regime classification · calls
```

- **Validation reads market data ONLY through `DatasetGateway`** (`read(candle…)`, `has()`,
  `coverage()`), plus the public Dataset DTOs (`Bar`, `DatasetQuery`, `TimeWindow`, enums).
  It never touches `market_candles`, readers, the catalog, or any MD-3 service — the Phase-4
  boundary guard already lists `app/Domain/Validation` as a consumer and fails the build on a
  bypass.
- **Regime classification lives in Validation**, not Dataset. Dataset readers are deliberately
  "boring" (no classification — the Reader Rule). So Validation classifies regime from the
  `Bar[]` it reads via the gateway. (The MD-3 `RegimeClassifier` stays put for the OI scorecard;
  Validation owns a candle-based one — see §7 for the shared-kernel option.)
- **Descriptive, evidence-only:** metrics are numbers; any human copy stays descriptive (the
  forbidden-vocabulary discipline from AN-1/4D applies to Validation surfaces too — it reports
  "44% in ranging, n=18," never "bad at ranging").

## 2. Domain model

New context **`app/Domain/Validation/`**.

### Enums
```
Direction   : bull | bear
Outcome     : correct | incorrect | flat | pending        (0.1% deadband, as in CommentaryValidation)
Regime      : trending_up | trending_down | range_bound | volatile | low_volatility | unknown
Style       : intraday | swing | positional | options
RunStatus   : queued | running | complete | failed
RunKind     : strategy (Mode A) | influencer_calls (Mode B)
ConfidenceTier : high | medium | low                      (by sample size — reuse 4D thresholds)
```

### Aggregates / entities
- **Influencer** — handle, name, platform, channel_url, cadence note.
- **StrategyDefinition** (Mode A) — name, optional `influencer_id`, instrument scope, timeframe,
  `Style`, `Ruleset`, `source_url`, `status`, `created_by`.
- **InfluencerCall** (Mode B) — influencer, instrument, `Direction`, entry zone, optional
  target/stop, `called_at`, `source_url`, timeframe.
- **ValidationRun** — an immutable, reproducible evaluation: `RunKind`, subject ref
  (strategy or influencer), instrument(s), window, dataset provenance (`DatasetId` + source),
  `clock_seed`, `RunStatus`.
- **ValidationTrade** — one outcome in a run: direction, entry/exit ts+price, qty, `pnl`,
  `r_multiple`, `mfe`, `mae`, `Regime`, exit reason (target|stop|time|signal). (For Mode B a
  "trade" is a scored call.)

### Value objects / DTOs (the product numbers)
```
Ruleset        entries: Condition[], exits: ExitRule[], risk: { sizeR, rr, maxBars }
Condition      indicator, operator(>|<|>=|<=|crosses), value | indicatorRef
ExitRule       kind(target|stop|time|signal), value
ValidationMetrics
   trades, winRate, expectancyR, profitFactor, avgWinR, avgLossR, maxDrawdownR,
   avgHoldingBars, sample, confidenceTier
RegimeMetrics  regime → ValidationMetrics (the headline split)
ValidationScore
   subject, overall: ValidationMetrics, byRegime: RegimeMetrics[],
   coverage: regimes-with-enough-data, confidenceTier, asOf
CallOutcome    call, priceAt, retClose, mfe, mae, Outcome, Regime, holdingBars
```

### Contracts (seams)
```
StrategyEvaluator   evaluate(Ruleset, Bar[]) : Signal[]            // Mode A rule engine
CallScorer          score(InfluencerCall, Bar[]) : CallOutcome     // Mode B forward scoring
RegimeClassifier    classify(Bar[]) : Regime                       // validation-owned, candle-based
MetricsCalculator   metrics(ValidationTrade[] | CallOutcome[]) : ValidationMetrics
ValidationScorecard build(subject) : ValidationScore               // derive-on-read rollup
MarketData (consumed): DatasetGateway only
```

## 3. Database schema

Trader-authored rows scope by `user_id`; the influencer catalog is global. Immutable runs →
a stored metric snapshot is sound (unlike live trader analytics, which stay derive-on-read).

```
influencers            id, handle, name, platform, channel_url, cadence_note, timestamps     (global)

strategy_definitions   id, influencer_id?, created_by(user_id, null=global), name,
                       instrument_scope(json), timeframe, style, ruleset(json),
                       source_url, status, timestamps

influencer_calls       id, influencer_id(fk), instrument, direction, entry_zone, target?,
                       stop?, timeframe, called_at, source_url, timestamps

validation_runs        id, kind(strategy|influencer_calls), strategy_definition_id?,
                       influencer_id?, instrument, timeframe, period_start, period_end,
                       dataset_source, contract_expiry?(''|'front'|date), clock_seed,
                       status, created_at, completed_at

validation_trades      id, validation_run_id(fk), direction, entry_at, entry_px, exit_at,
                       exit_px, qty, pnl, r_multiple, mfe, mae, regime, exit_reason

validation_metrics     validation_run_id(fk), trades, win_rate, expectancy_r, profit_factor,
                       avg_win_r, avg_loss_r, max_drawdown_r, avg_holding_bars, sample,
                       confidence_tier, by_regime(json)        -- snapshot per immutable run

validation_score       DERIVE-ON-READ (no table) — blends a subject's runs/calls into the
                       overall + per-regime ValidationScore via ValidationScorecard
```

Mode B note: `CallOutcome` can be derive-on-read from `influencer_calls` + gateway candles, or
persisted as `validation_trades` under an `influencer_calls` run — the latter keeps one ledger
shape for both modes and one metrics path.

## 4. The six objectives → where they live

1. **Strategy Registry** — `influencers` + `strategy_definitions` (+ the `Ruleset` DSL).
2. **Validation Run Engine** — `StrategyEvaluator` + a `ValidationRunEngine` service: pulls
   candles via `DatasetGateway` (gated by `DatasetPrecondition.has()`), evaluates the ruleset
   bar-by-bar, opens/closes paper trades → `validation_trades`. Deterministic (`clock_seed`),
   records dataset provenance for reproducibility.
3. **Influencer Call Registry (Mode B)** — `influencer_calls` + `CallScorer` (forward returns
   from `called_at` via gateway candles; `Outcome` with the 0.1% deadband; regime at call time).
4. **Validation Metrics** — `MetricsCalculator` over a run's trades/outcomes: win rate,
   expectancy (R), profit factor, avg win/loss, max DD, sample, confidence tier.
5. **Regime-Aware Validation** — every metric split by `Regime` (`RegimeMetrics`); each split
   carries its own sample + confidence tier; the scorecard leads with the regime split, never a
   lone headline (the 4D discipline). This is the differentiator.
6. **DatasetGateway Integration** — the *only* market-data access. Mode A reads continuous
   front-month (`contractExpiry='front'`) for futures / spot for indices; Mode B reads candles
   forward from each call. `has()` refuses runs on insufficient coverage (no garbage metrics).

## 5. Dependency graph (binding)

```
                       ┌───────────────────────────────┐
   (future: Research,  │      Validation  context      │
    UI, AI) ──────────►│   (app/Domain/Validation/)    │
                       └───────────────┬───────────────┘
                                       │ MAY DEPEND ON
        ┌──────────────────────────────┼──────────────────────────────┐
        ▼                              ▼                               ▼
   DatasetGateway              DatasetPrecondition            Dataset public DTOs/enums
   (read · has · coverage)     (enough data?)                 (Bar, DatasetQuery, TimeWindow…)
                                       │
   ── OWNS (internal) ────────────────┼───────────────────────────────────
        StrategyEvaluator · CallScorer · RegimeClassifier(candle) ·
        MetricsCalculator · ValidationScorecard · the registries
                                       │
   ── MUST NOT DEPEND ON ──────────────┼───────────────────────────────────
        ✗ Dataset internals (Readers, Models, market_candles, Catalog)  — gateway only
        ✗ MarketData storage models / MD-3 services (OptionChainMigration, RegimeClassifier, …)
        ✗ Replay   ✗ Backtest   ✗ Research   ✗ AI   ✗ Analytics (trader-behavioral)
```

- **Direction:** Validation → Dataset(gateway). Never the reverse.
- **Enforced today:** the Phase-4 `DatasetBoundaryGuardTest` already scans `app/Domain/Validation`;
  importing a storage model / reader / MD-3 service fails the build. Extend the guard's forbidden
  list with `App\Domain\{Replay,Backtest,Research}` for Validation as those contexts appear.

## 6. Execution roadmap (architecture sequence — Mode B first)

Mode B is the shortest path to the product value (the influencer evidence) and needs only calls
+ candles, both available now. Mode A (the rule engine) is heavier, so it follows.

| Phase | Deliverable | Why / depends on |
|---|---|---|
| **V1** | Enums + DTOs + contracts (domain primitives) | pure; the seam |
| **V2** | Registries: `influencers`, `influencer_calls`, `strategy_definitions` (+ Ruleset DSL) | tables/models |
| **V3** | **Mode B**: `CallScorer` (gateway candles → `CallOutcome`) + validation-owned `RegimeClassifier` | ships the "127 calls" evidence first |
| **V4** | `MetricsCalculator` + `RegimeMetrics` + `ValidationScorecard` (derive-on-read) | shared by both modes |
| **V5** | **Mode A**: `StrategyEvaluator` + `ValidationRunEngine` + `validation_runs/_trades/_metrics` | rule eval over candle stream; gated by `DatasetPrecondition` |
| **V6** | Integration tests + guard extension + the cross-mode scorecard | locks SSOT + reproducibility |

Definition of done per phase: tests green; no consumer bypasses `DatasetGateway` (guard);
runs are reproducible (clock seed + recorded dataset provenance); copy stays descriptive.

## 7. Open decisions (for the owner, before V3 starts)

1. **Mode-B call sourcing** — manual entry first (honest MVP, no ToS/transcription risk), or
   scrape/transcribe YouTube later? *Recommend manual first.*
2. **Regime kernel** — Validation owns a candle-based `RegimeClassifier` (clean per the rules),
   which duplicates the MD-3 one's logic. Accept the duplication now, or extract a neutral
   `app/Domain/Shared/Regime` kernel both consume? *Recommend duplicate now, extract if a third
   consumer appears.*
3. **Profit-factor / expectancy basis** — R-multiples (needs a stop per call/trade) vs raw %
   return. Mode A has stops in the ruleset; Mode-B calls may lack a stop → expectancy in % with
   PF from gross win/loss. *Recommend: R when a stop exists, else %, and label which.*
4. **Instrument scope for v1** — keep to the Dataset-covered set (NIFTY family + MCX) where
   candles exist, before promising equities/crypto.

> Architecture only — **no code, no migrations, no UI.** Deliverable: the Validation context
> shape, its domain model + schema, the binding dependency graph (gateway-only market data),
> and a Mode-B-first roadmap. Implementation begins on owner go-ahead, starting at V1.
