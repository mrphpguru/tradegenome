# TradeGenome — Analytics Foundation (Phase AN-1)

> Canonical architecture reference for the behavioral analytics layer.
> Owned by the Analytics domain. Read this before adding any metric, report, or visualization.

## 1. Purpose & Scope

The analytics layer extracts **behavioral meaning** from the structured data the rest of the system already captures. It is deliberately a **read-only derivation layer** — it never writes to the domain, never owns its own truth, and never interprets results on the user's behalf.

**In scope for AN-1**:
- Architectural foundation, value objects, query/metric/report boundary
- Five report categories matching the product brief:
    1. Execution Behavior — frequency-based counts (scale-ins, partial exits, hedges, hold duration)
    2. Behavioral Signal Correlations — cohort splits keyed by signal type
    3. Review / Cognition Correlations — cognition rating × outcome
    4. Strategy Evolution — per-version aggregates
    5. Workflow Friction — derived from `workflow_events`
- CLI consumer (`php artisan analytics:report …`)
- Test infrastructure (fixture traders, replay-invariance harness)

**Explicitly out of scope for AN-1**:
- Snapshots / materialization (deferred to AN-2 — see §10)
- Livewire dashboards (visualization comes after correctness)
- AI summaries, coaching, predictions, gamification
- Statistical significance scoring

## 2. Architectural Overview

```
┌─────────────────────────────────────────────────────────────────────┐
│  Tier B — Memoized projections (analytics_snapshots)  DEFERRED      │
│                                                                     │
│  Not in AN-1. Will be added only after profiling proves an actual   │
│  bottleneck AND the metric's input is stable.                       │
└──────────────────────────────▲──────────────────────────────────────┘
                               │  falls back to ↓
┌─────────────────────────────────────────────────────────────────────┐
│  Tier A — Canonical compute  (deterministic, derived on read)       │
│  app/Domain/Analytics/{DTOs, Enums, Queries, Metrics, Reports,      │
│                        Services}                                    │
└──────────────────────────────▲──────────────────────────────────────┘
                               │  reads through ↓
┌─────────────────────────────────────────────────────────────────────┐
│  Existing repositories (Execution, Behavior, Review, Journal,       │
│  Evidence, WorkflowEvents, Strategy)                                │
└─────────────────────────────────────────────────────────────────────┘
```

**Analytics is a one-way dependency**: it depends on every other domain, no other domain depends on it. This keeps the rest of the system unaware of analytics existence and prevents circular coupling.

## 3. Domain Layout

```
app/Domain/Analytics/
├── DTOs/             # Period, Scope, Cohort, MetricValue, CohortReportRow, ReportResult
├── Enums/            # PeriodGranularity, MetricKey, CohortDimension
├── Queries/          # Read-only query objects: typed datasets from repositories
├── Metrics/          # Pure stateless calculators (no DB)
├── Reports/          # Composers stitching Queries + Metrics into named reports
├── Services/         # Facades called by CLI (and later Livewire)
└── Support/          # Helpers shared across metrics (period math, percentile, etc.)
```

| Module | Knows about | Tests against |
|---|---|---|
| `DTOs/`, `Enums/` | Nothing | Type assertions only |
| `Metrics/` | DTOs/Enums | Hand-built `Collection` fixtures — milliseconds, no DB |
| `Queries/` | Existing repositories + raw Eloquent for joins | SQLite in-memory with `RefreshDatabase` |
| `Reports/` | Queries + Metrics | Fixture trader scenarios end-to-end |
| `Services/` | Reports | Thin facades; usually no dedicated test |

## 4. Read-Only Invariant

The Analytics domain **must not**:
- Write to any database table
- Mutate any domain model
- Dispatch any event that triggers writes elsewhere
- Cache anything across requests

Violating this invariant is the fastest path to "the report says X but the data says Y" bugs. If a calculation feels too expensive, the answer is profiling + adding a snapshot in AN-2, never a side-effect in AN-1.

## 5. Derive-on-Read Principle (no snapshots in AN-1)

Every metric is computed from raw rows on every read.

**Why**:
- `ExecutionLifecycleOrchestrator::replay()` can mutate `realized_pnl`, `realized_r`, and behavioral signals at any time. Cached numbers silently rot.
- Single source of truth — the calculation IS the documentation.
- Evidence-backed by construction — every reported number can name the rows it summed.
- Analytics semantics are still stabilizing. Caching before that's settled bakes in mistakes.

**Decision of record (AN-1)**: snapshots deferred to AN-2.

**Truth before caching.** Snapshots become legitimate only once:
1. Real usage scale exists
2. Profiling proves an actual bottleneck (not a hypothetical one)
3. Rebuild semantics are fully trusted

When that day comes, see §10.

## 6. `Period` and `Scope` Value Objects

Every query, metric, and report accepts `(Period, Scope)`. This is the only public-facing contract surface; downstream code never assembles its own time windows or filters.

```php
final readonly class Period
{
    public function __construct(
        public CarbonImmutable $start,         // inclusive, in user timezone
        public CarbonImmutable $end,           // exclusive, in user timezone
        public PeriodGranularity $granularity, // Day | Week | Month | Quarter | Version | Custom
        public string $label,                  // "May 2026", "v3", "Last 30 days"
    ) {}
}

final readonly class Scope
{
    public function __construct(
        public int $userId,
        public ?int $strategyId = null,
        public ?int $strategyVersionId = null,
        public ?string $symbol = null,
        public ?Market $market = null,
        public ?ExecutionEnvironment $environment = null,  // live | paper | backtest
    ) {}
}
```

### Period anchoring rule

Each metric documents which timestamp anchors its period bucket — this rule is **load-bearing for replayability** and must never be inferred:

| Metric family | Anchored on |
|---|---|
| Outcome (pnl, R, win rate, expectancy) | `strategy_executions.closed_at` |
| Behavior frequency (scale-ins, hedges) | `strategy_executions.planned_at` |
| Cognition (confidence, discipline, emotion) | `execution_review_versions.submitted_at` |
| Workflow (hesitation, reflection lag, abandonment) | `workflow_events.happened_at` |

### Timezone correctness

Period boundaries are computed in the **user's timezone**. The DB stores UTC; the query layer converts.

This is why AN-1 adds `users.timezone` (varchar(64), default `Asia/Kolkata`) — see migration `2026_05_17_140000_add_timezone_to_users_table`.

Strategy-version periods are first-class: `granularity: Version, start: version.effective_from, end: nextVersion?->effective_from ?? null`. This lets "v1 vs v2 expectancy" use the same machinery as "May vs June expectancy."

## 7. Correlation Philosophy: Cohort Splits, Not Coefficients

**No Pearson/Spearman.** Statistical correlation is theatre at this dataset size — even an active trader has at most a few thousand closed executions, and most "correlations" are tiny cohorts where coefficients are noise. Also: AI-flavoured interpretation is explicitly out of scope.

**The canonical correlation primitive is the cohort split**:

```
cohort_split(base_query, predicate) → {
    matching:    { sample_size, metric_bundle },
    complement:  { sample_size, metric_bundle },
    delta:       metric_bundle,
}
```

Every "correlation" listed in the brief becomes a cohort split:

| Brief example | Cohort predicate | Outcome metric |
|---|---|---|
| `averaged_loser` vs expectancy | execution has signal of type `averaged_loser` | expectancy |
| `scaled_winner` vs win rate | execution has signal of type `scaled_winner` | win rate |
| `oversized_position` vs drawdown | execution has signal of type `oversized_position` | max drawdown |
| `confidence_before` vs outcome | bucket by `confidence_before_trade` 1..5 | expectancy, win rate, avg R |
| `followed_plan` vs expectancy | `followed_plan` enum value | expectancy |
| perception vs reality | `dominant_emotion='confident' AND realized_r < 0` | count, lost capital |

Reports return **both cohorts side-by-side with sample sizes**. The trader interprets the delta themselves. No p-values, no "significant" labels, no hidden judgement.

**Proposed engine**:

```php
final class CohortAnalyzer
{
    public function analyze(
        BaseQuery $base,
        CohortPredicate $predicate,
        array $metrics,             // list<MetricCalculator>
        ?int $minSampleSize = 3,    // suppress noisy cohorts in display
    ): CohortReport;
}
```

Predicates are composable (`AndPredicate`, `OrPredicate`, `NotPredicate`) so `(averaged_loser AND no_journal)` reuses the same engine.

## 8. Strategy-Version-Aware Analytics

`strategy_version_id` is already on every `strategy_execution` and `execution_review`. Version comparison is therefore a `Scope` filter, not a separate code path.

The canonical "did my edit help?" report is `StrategyEvolutionReport(strategyId)`:
- One row per version
- Columns: sample size, expectancy, win rate, average R, discipline score, signal frequency distribution
- Delta column showing change vs prior version

`StrategyVersion.effective_from` defines the period boundary; the version remains "active" until the next version's `effective_from` (or `now()` if it's the latest).

## 9. Replay Consistency Rules

**The lifecycle orchestrator is the only legitimate cause of analytics mutation.** `ExecutionLifecycleOrchestrator::replay()` is idempotent and deterministic, but re-running it on an existing execution can shift signals or `realized_pnl` if a leg was edited. Analytics computed live always reflects current truth — that is correct behavior, not a bug.

**Rule 1**: every report DTO carries `data_as_of` = `MAX(updated_at)` over its source rows. Two reports are comparable iff their `data_as_of` matches. UI/CLI displays this so consumers can detect drift.

**Rule 2**: when snapshots arrive (AN-2), they store `source_max_updated_at`. Stale-detection compares this against the live `MAX(updated_at)`; a mismatch triggers fallback to live compute and enqueues a rebuild job.

**Rule 3**: when `ExecutionLifecycleOrchestrator::replay()` changes `realized_pnl` or `realized_r` on a previously-closed execution, an `execution.replay_mutated` workflow event is recorded with `previous_pnl` / `new_pnl` / `previous_r` / `new_r` context. The initial materialization at close does NOT fire — only retroactive changes do. This makes "this number changed because legs were edited on 2026-05-20" queryable from `workflow_events`. Shipped in AN-1 step 8.

## 10. Materialization Strategy — Deferred to AN-2

Restating for clarity: **AN-1 ships zero materialized analytics.** Every metric is derive-on-read.

When materialization is eventually warranted (and only when), the proposed shape is:

```
analytics_snapshots
  id                       bigint PK
  user_id                  bigint FK
  metric_key               varchar(64)      e.g. 'expectancy_v1'
  scope_hash               char(40)         sha1 of canonicalized Scope+Period JSON
  payload                  json
  source_max_updated_at    timestamp        for stale-detection
  computed_at              timestamp
  computed_by_version      varchar(16)      calculator class version
INDEX (user_id, metric_key, scope_hash, computed_at DESC)
```

**Rules for snapshots when they arrive**:
1. **Append-only** — never UPDATE. New computation = new row.
2. **Rebuildable** — every `metric_key` maps to a `MetricCalculator` class. `php artisan analytics:rebuild --key=...` is canonical.
3. **Stale-detection** — read path checks `latest_source.updated_at > snapshot.source_max_updated_at` → falls back to live compute and enqueues rebuild.
4. **Versioned** — `computed_by_version` records the calculator version. Reading old snapshots with a newer calculator triggers rebuild.

Do not pre-build any of this in AN-1.

## 11. Service/Query Boundary

```
┌─────────── CLI (AN-1) / Livewire (AN-2+) ──────────┐
│  Calls ONLY: AnalyticsService                      │
└───────────────────────────▲────────────────────────┘
                            │  orchestrates
┌─────────── Analytics/Services ─────────────────────┐
│  AnalyticsService — facade                         │
│  → calls Reports                                   │
└───────────────────────────▲────────────────────────┘
                            │  composes
┌─────────── Analytics/Reports ──────────────────────┐
│  Stitch Queries + Metrics into a named,            │
│  scope+period ReportResult DTO                     │
└───────┬──────────────────────────▲─────────────────┘
        │ reads                    │ uses
        ▼                          │
┌───────────────────┐    ┌─────────┴────────────────┐
│ Analytics/Queries │    │ Analytics/Metrics        │
│ raw data scopes   │    │ pure calculators         │
│ (DB access)       │    │ (no DB, no time, pure)   │
└───────────────────┘    └──────────────────────────┘
```

**Why this matters for tests**:
- `Metrics/*` tested with hand-built Collections → fast, deterministic
- `Queries/*` integration-tested against SQLite in-memory
- `Reports/*` smoke-tested end-to-end with a fixture trader
- `Services/*` thin enough to skip dedicated tests

## 12. Implementation Sequencing

Strictly bottom-up — types first, then pure calculators, then queries, then reports, then service, then CLI consumer.

| Step | Deliverable | Status |
|---|---|---|
| 0 | This document accepted | ✅ |
| 1 | `users.timezone` migration | ✅ `2026_05_17_140000_add_timezone_to_users_table` |
| 2 | `Analytics/DTOs/` + `Analytics/Enums/` | ✅ `Period`, `Scope`, `MetricValue`, `CohortReportRow`, `CohortReport`, `PeriodGranularity`, `MetricKey`, `CognitionDimension` |
| 3 | `Analytics/Support/` | ✅ `PeriodFactory`, `Percentile` |
| 4 | `Analytics/Metrics/` core + `CohortAnalyzer` | ✅ `TradeCount`, `WinRate`, `Expectancy`, `AverageR`, `MedianR`, `MaxDrawdown`, `AverageHoldDuration`, `LegKindFrequency`, `RDistribution`, `HedgeUsageFrequency`, `AverageDisciplineScore`, `CohortAnalyzer` |
| 5 | `Analytics/Queries/` | ✅ `ClosedExecutionsInPeriod`, `LegsInPeriod`, `SignalsInPeriod`, `ReviewVersionsInPeriod`, `WorkflowEventsInPeriod` |
| 6 | `ExecutionBehaviorReport` | ✅ with fixture-trader test + replay-invariance check |
| 7 | `SignalCorrelationReport` | ✅ cohort splits + sample-size suppression + non-causal language guard |
| 8 | `execution.replay_mutated` workflow event hook (§9 Rule 3) | ✅ before/after context; fires only on retroactive mutations |
| 9 | `CognitionMismatchReport` | ✅ followed_plan / dominant_emotion / confidence_before buckets + 3 named perception-mismatch cohorts |
| 10 | `StrategyEvolutionReport` | ✅ per-version rows with delta-vs-prior; requires `Scope::strategyId` |
| 11 | `WorkflowFrictionReport` | ✅ reflection lag, decision hesitation, action failure rate, abandoned workflows — all from `workflow_events` |
| 12 | `AnalyticsService` facade | ✅ thin DI dispatcher — single entry point for CLI / future Livewire |
| 13 | `php artisan analytics:report` CLI | ✅ five `--type` values, five plain-text table renderers, period parsing via `PeriodFactory`, timezone read from `users.timezone` |

**AN-1 is shipped.** Visualization (Livewire dashboards) is **AN-2 or later**, after AN-1 reports stabilize.

## 13. Testing Philosophy

**Five rings, fastest-first**:

1. **DTO / Enum** — type assertions only; trivial.
2. **Metric calculators** — pure functions on `Collection` fixtures. One test per metric per edge case (empty input, single row, mixed long/short, win/loss/breakeven, decimal precision). No DB. Each test under 100ms.
3. **Queries** — SQLite in-memory + `RefreshDatabase`. Test ranges, scoping, joins. Match existing test conventions.
4. **Reports** — fixture trader factory (`AnalyticsFixtures::makeRealisticTrader(...)`) that seeds executions/legs/signals/reviews matching a known scenario. Assert report rows.
5. **Replay-invariance** — given a fixture scenario, build report → mutate one leg → re-run replay → re-build report → assert `data_as_of` changed AND each affected metric updated as predicted. Catches the entire class of "did we accidentally cache something" bugs.

**Anti-tests** — things we explicitly do **not** test:
- Database scalability ("does it handle 10M rows") — that's MySQL's job, not ours
- Statistical significance of cohorts — out of scope per §7
- Visualization correctness — there's no visualization yet

**Determinism check**: every metric test asserts `f(input) === f(input)` over a few runs. Trivial but catches non-determinism from `array_unique`, unstable sort, accidental `Carbon::now()` leakage into pure functions.

## 14. Decisions of Record

These decisions were ratified at the close of AN-1 design. Treat them as load-bearing — revisit only with explicit cause.

| # | Decision | Rationale |
|---|---|---|
| 1 | **Snapshots deferred to AN-2.** No materialization in AN-1. | Replay mutation still exists; semantics still stabilizing. Truth before caching. |
| 2 | **`users.timezone` added now**, default `Asia/Kolkata`. No hardcoding. | Period boundaries depend on local trading day. Future global usage. Replay consistency. |
| 3 | **CLI first**, Livewire later. | Analytical correctness before visualization. Trusted outputs become a visualization input. |
| 4 | **Reports in-memory only.** No `report_runs` table. | Analytics semantics still evolving; premature persistence risks stale interpretation models. |
| 5 | **This document is canonical.** Lives at `docs/ANALYTICS_FOUNDATION.md`. | Architectural continuity across contributors and AI phases. |

## 15. Future Considerations (out of AN-1)

- **AN-2** — Livewire dashboards consuming AnalyticsService; profiling-driven snapshot introduction
- **AN-3** — `report_runs` persistence for historical report comparisons
- **AN-4** — AI interpretation layer (LLM consuming canonical report payloads) — explicitly out of analytics, lives in `app/Domain/AI/`
- **Evidence-aware metrics** — once evidence has AI-generated labels (Phase 6+), it becomes another raw source readable by Queries; no analytics architecture change required
