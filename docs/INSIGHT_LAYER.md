# TradeGenome — Insight Layer (Phase AN-2)

> Canonical architecture reference for the trader-facing analytical surfaces.
> Owned by the Insights domain. Read this before adding any insight card, builder, or embedded surface.
> Builds on `docs/ANALYTICS_FOUNDATION.md` — read that first.

## 1. Purpose & Scope

The insight layer is how analytical meaning **surfaces inside the trader's workflow**. It is *not* a dashboard system. It is *not* an `/analytics` route. It composes the AN-1 report substrate into small, typed, descriptive observations rendered alongside the entity the trader is already looking at.

**The product question this layer answers**: *"As a trader looking at this execution / strategy / week, what should I notice that I'd miss otherwise?"*

**The product question this layer refuses to answer**: *"What does this all mean about me?"* — that is interpretation, AI/coaching territory, out of scope.

**In scope for AN-2**:
- New `app/Domain/Insights/` domain — typed card DTOs + builders + service facade
- New `app/Livewire/Insights/` surface components mounted into existing trader pages
- Four embedded surfaces, sequenced:
    1. **Execution review** (highest leverage — ships first)
    2. **Historical replay** (closed-execution workspace)
    3. **Strategy pages** (strategies.show)
    4. **Workflow reflection** (journal/review timing context)
- Same descriptive-not-causal language guard as AN-1 reports
- Same MIN_SAMPLE_SIZE suppression discipline, but **surfaced explicitly** as "not enough data yet" rather than silently hidden

**Explicitly out of scope for AN-2**:
- A standalone `/admin/insights` index — surfaces are embedded only
- Any chart (line/bar/area) — defer all visualization to AN-3 once cards prove themselves textually
- Cross-trader benchmarks — single-tenant invariant holds
- AI summaries or coaching language — banned by guard, same as AN-1 reports
- "Recommended actions" — descriptive observations only
- Insight surfacing telemetry (which card the trader saw when) — deferred to AN-3 (YAGNI per the decisions)
- Card caching / snapshots — derive-on-read invariant from AN-1 §5 holds

## 2. Architectural Overview

```
┌─────────────────────────────────────────────────────────────────────┐
│  Existing trader pages (executions.review, executions.show, etc.)   │
│  Mount Livewire components from app/Livewire/Insights/              │
└──────────────────────────────▲──────────────────────────────────────┘
                               │  renders typed cards from
┌─────────────────────────────────────────────────────────────────────┐
│  app/Domain/Insights/                                               │
│    Services/InsightService — sole facade                            │
│    Builders/  — compose AnalyticsService output into Card DTOs      │
│    Cards/     — typed card DTOs (one class per card concept)        │
│    DTOs/      — BaselineDescriptor + shared value objects           │
└──────────────────────────────▲──────────────────────────────────────┘
                               │  consumes ONLY
┌─────────────────────────────────────────────────────────────────────┐
│  AnalyticsService (AN-1, frozen contract)                           │
└─────────────────────────────────────────────────────────────────────┘
```

**Critical boundary rule**: `app/Domain/Insights/` consumes `AnalyticsService` and nothing else. Builders MUST NOT touch repositories, models, or queries directly. If a builder needs data the analytics layer doesn't expose yet, the right move is to add a method to `AnalyticsService` — never to bypass it. This keeps the layer cake intact:

- **Analytics** answers *"What is true in the data?"* (pure computation)
- **Insights** answers *"What contextual observation should surface here?"* (narrative composition)

## 3. Domain Layout

```
app/Domain/Insights/
├── Cards/         # Typed Card DTOs — one class per card concept
├── Builders/      # Per-card composer; pulls from AnalyticsService, returns Card DTO
├── DTOs/          # BaselineDescriptor, shared value objects
├── Enums/         # CardKey, possibly BaselineScope hints
└── Services/      # InsightService — sole entry point for outside callers
```

```
app/Livewire/Insights/
├── ExecutionInsightCards.php        # mounted on execution-review-form
├── ClosedExecutionInsights.php      # mounted on execution workspace (closed state)
├── StrategyEvolutionPanel.php       # mounted on strategy.show
└── WorkflowReflectionInsights.php   # mounted near journal form / sidebar
```

```
resources/views/livewire/insights/
└── partials/
    └── card.blade.php   # shared card-rendering partial
```

| Module | Knows about | Tests against |
|---|---|---|
| `Cards/`, `DTOs/`, `Enums/` | Nothing | Type assertions only |
| `Builders/` | `AnalyticsService` (DI) + Card DTOs | Hand-built `*ReportResult` fixtures (no DB), or DB-backed smoke tests |
| `Services/` | Builders | Thin facade; minimal tests |
| `Livewire/Insights/` | `InsightService` only | End-to-end with `Livewire::test` |

## 4. The Card Contract

Every card DTO is `final readonly`. Each card carries:

| Field | Purpose |
|---|---|
| `title` | Short headline shown at the top of the card |
| `observation` | One narrative sentence describing the comparison, descriptive only |
| `thisValue` (`MetricValue`) | The current entity's value (this execution, this version, etc.) |
| `baselineValue` (`?MetricValue`) | The baseline value to compare against, or null if N/A |
| `baseline` (`BaselineDescriptor`) | What the baseline IS — scope + period + human label |
| `sufficientSample` (bool) | True iff baseline `sampleSize ≥ minSampleSize` |
| `baselineSampleSize` (int) | n of the baseline cohort |
| `minSampleSize` (int) | Threshold (typically 3, inherited from AN-1) |

When `sufficientSample` is false, the renderer shows **"Not enough data yet — baseline n={baselineSampleSize}, need {minSampleSize}"** in place of the delta. Absence of data is itself feedback to the trader.

Card DTOs are **long-lived system interfaces**, same rule as `*ReportResult`. Add fields by appending; renaming is breaking.

### Initial card set (Execution Review surface, AN-2 step 3)

| Card | When it shows | What it compares |
|---|---|---|
| `ExecutionVsHistoryCard` | Always on a closed execution review | This execution's `realized_pnl` vs the baseline cohort's expectancy |
| `HoldDurationVsHistoryCard` | When `opened_at`/`closed_at` known | This execution's hold-minutes vs the baseline cohort's average hold |
| `ConfidenceVsOutcomeCard` | When current review version has `confidence_before_trade` | The trader's win-rate at *this confidence level* on the baseline cohort, alongside the current outcome |
| `BehavioralSignalContextCard` | When this execution has any active behavioral signals | Baseline cohort's expectancy *with* that signal vs *without* — i.e. how this signal has historically correlated with outcome for this trader on this scope |

Each gets its own typed Card DTO and its own builder class. Renderers branch on `instanceof` (or a `cardKey` enum for serialization).

## 5. Baseline Defaults (Decisions of Record)

These are the load-bearing defaults. Per-card overrides may exist later, but the defaults are baked in.

| Default | Value | Why |
|---|---|---|
| **Baseline scope** | Same strategy + same symbol | Meaningful behavioral comparability without overfitting to a single version or diluting with the trader's full history. |
| **Baseline period** | Last 90 days | 30 days is too noisy for real trading behavior; 90 gives behavioral stability while remaining operationally relevant. |
| **Minimum sample size** | 3 (inherited from `SignalCorrelationReport::MIN_SAMPLE_SIZE`) | Conservative. Insufficient cohorts produce "not enough data yet" cards, not silent hiding. |

**Every card surfaces its baseline.** The `BaselineDescriptor.label` appears in the card itself ("Same strategy & symbol, last 90 days, n=12"). The trader can always interrogate why a comparison says what it says.

### `BaselineDescriptor` value object

```php
final readonly class BaselineDescriptor
{
    public function __construct(
        public string $label,        // "Same strategy + same symbol, last 90 days"
        public Period $period,       // for queryability
        public Scope $scope,         // for queryability
        public int $sampleSize,      // baseline cohort size
    ) {}
}
```

## 6. The Four Surfaces (sequenced)

Build order is **execution review first**, then historical replay, then strategy pages, then workflow reflection. Each surface ships independently with its own Livewire component and its own card set.

### Surface 1 — Execution Review *(✅ shipped at steps 1-6)*

**Where**: `resources/views/livewire/executions/execution-review-form.blade.php`
**Component**: `App\Livewire\Insights\ExecutionInsightCards`
**Cards** (initial): `ExecutionVsHistoryCard`, `HoldDurationVsHistoryCard`, `BehavioralSignalContextCard`.
`ConfidenceVsOutcomeCard` was deferred from the initial set at the trader-validation step to keep card count intentionally low.
**Placement**: Above the structured review questions, after the outcome summary. The cards become the *context for reflection*.

### Surface 2 — Historical Replay (closed execution workspace) *(✅ shipped at step 8)*

**Where**: `resources/views/livewire/executions/execution-workspace.blade.php` (only when `$isClosed`)
**Component**: Rendered directly by the existing `ExecutionWorkspace` Livewire — `InsightService` is injected into its `render()` and insight cards are merged into the existing leg/evidence `$timelineItems` collection. No standalone `ClosedExecutionInsights` component proved necessary; the integration is timeline-level.
**Cards**: same three as Execution Review (`ExecutionVsHistoryCard`, `HoldDurationVsHistoryCard`, `BehavioralSignalContextCard`) — but placed as timeline footnotes rather than a side panel.
**Placement rules** (timeline-contextual, NOT dashboard):
- `BehavioralSignalContextCard` → one footnote at `signal.detected_at + 1s` for each unique signal type on the execution. Renders as a quiet "signal context" footnote immediately after the leg row whose signal it contextualises.
- `ExecutionVsHistoryCard` → footnote at `closed_at + 1s`.
- `HoldDurationVsHistoryCard` → footnote at `closed_at + 2s`.
Cards have their own visual treatment (sky-toned dot, smaller text, muted background) so they read as commentary, not events.

### Surface 3 — Strategy Pages

**Where**: `resources/views/admin/strategies/show.blade.php`
**Component**: `App\Livewire\Insights\StrategyEvolutionPanel`
**Cards**: per-version rows derived directly from `AnalyticsService::strategyEvolution(...)` — this surface is the AN-2 home for the AN-1 strategy-evolution report.
**Placement**: Inline section on the strategy show page.

### Surface 4 — Workflow Reflection *(✅ shipped at step 10)*

**Where**: Trader dashboard (`/admin/dashboard`), in the right column under recent-lessons. Trader-level operational rhythm sits naturally on the dashboard, not on a per-execution surface.
**Component**: `App\Livewire\Insights\WorkflowReflectionInsights`
**Cards** (3): `ReflectionRhythmCard`, `EntryRhythmCard`, `FormErgonomicsCard`.
Each narrates one operational rhythm signal: *"Reviews usually arrived within 20 min of close (median over 14 reflections, last 7 days)."*
**Baseline period override**: this surface uses a **7-day rolling window** via `WorkflowBaselineFactory::BASELINE_DAYS = 7`, much shorter than other surfaces' 90/365-day baselines. Operational rhythm changes quickly; week-over-week is the natural cadence for "how am I working" awareness.
**Wording discipline**: this is the highest-risk surface for accidentally feeling judgmental. Card language describes the FORM (ergonomics) or the RHYTHM (timing pattern), never the trader's habits. The test guard adds 30+ extra forbidden words beyond the standard non-causal list: `tend`, `tendency`, `often`, `rarely`, `consistently`, `delay`, `habit`, `prone to`, `pattern of`, `slow`, `fast`, `hesitant`, `hesitation`, `monitoring`, `surveillance`, etc.
**Cards always render** (even with zero data) — they display the explicit "Not enough data yet — need at least 3 close-and-journal pairings in the last 7 days, currently n=0" message. Sparse data becomes onboarding feedback rather than silence.

## 7. Suppression Behavior

Insufficient cohorts (`baselineSampleSize < minSampleSize`) **must not be silently hidden**. The card still renders, but in a muted "not enough data yet" state. This turns the absence of evidence into trader feedback:

> *"Hold duration vs your baseline — not enough data yet (baseline n=2, need 3). Review more NIFTY long executions on this strategy to unlock this insight."*

This is materially different from AN-1 report behavior, where `sufficientRows()` is the default helper. In the UI layer, suppression-via-silence creates a worse trader experience than transparent absence.

A future "show all" debug toggle is permissible but not required for AN-2.

## 8. Replay Consistency & Freshness

Cards are **always recomputed on page load** — no caching, no snapshots. This preserves the derive-on-read invariant from `ANALYTICS_FOUNDATION.md` §5, and prevents stale insights from contaminating the trader's reflection.

Every card's `BaselineDescriptor` carries the baseline's `Period`, so the trader can see exactly which window the comparison drew from. Replay mutations (audited via `execution.replay_mutated`) flow through naturally — the next page load reflects them.

If a card becomes too expensive to compute on every render, the right fix is to optimise the underlying analytics query (or eventually adopt `analytics_snapshots` from `ANALYTICS_FOUNDATION.md` §10) — **never** introduce a hidden cache in the Insights layer.

## 9. Implementation Sequencing

Strictly surface-by-surface, bottom-up within each surface.

| Step | Deliverable | Done when |
|---|---|---|
| 0 | This document accepted | ✅ this turn |
| 1 | `app/Domain/Insights/` skeleton — `BaselineDescriptor`, `CardKey` enum, shared types | Types compile, no logic |
| 2 | `InsightService` facade — empty initially, gains methods as builders ship | DI-resolvable; pass-through to builders |
| 3 | Execution Review cards: `ExecutionVsHistoryCard`, `HoldDurationVsHistoryCard`, `ConfidenceVsOutcomeCard`, `BehavioralSignalContextCard` + their builders | Unit tests pass with hand-built `*ReportResult` fixtures (no DB) |
| 4 | `App\Livewire\Insights\ExecutionInsightCards` component + shared card blade partial | Renders all four cards; sufficient/insufficient states; respects authorization |
| 5 | Mount cards into `execution-review-form.blade.php` above structured questions | End-to-end test: closed execution with enough baseline → cards visible; sparse data → "not enough data yet" copy visible |
| 6 | Non-causal-language guard test for every Card DTO description / observation | Locks descriptive discipline structurally, same as AN-1 reports |
| 7 | **PAUSE — validate Execution Review surface feels right before more surfaces** | ✅ trader signoff received; observational wording and 3-card restraint approved |
| 8 | Historical Replay surface — `ExecutionWorkspace` consumes `InsightService`, cards interleaved into the leg/evidence timeline as quiet footnotes | ✅ shipped; signal-context footnotes attach to their signal's `detected_at`, summary cards at `closed_at + 1s/2s`; tests pass |
| 9 | Strategy Pages surface — `StrategyEvolutionPanel` consuming `AnalyticsService::strategyEvolution(...)` | ✅ shipped; 3 narrative cards under recent-trades; 365-day baseline override; single-version strategies render nothing |
| 10 | Workflow Reflection surface — `WorkflowReflectionInsights` consuming `AnalyticsService::workflowFriction(...)` | ✅ shipped; mounted on trader dashboard; 7-day baseline override; 30+ extra forbidden words in test guard for surveillance-tone protection |

Step 7 is a **deliberate pause**, not a stretch. The AN-2 brief is explicit about restraint; shipping all four surfaces in one go without trader validation risks dashboard theater by accident.

**AN-2 is shipped.** All four surfaces live, 214 tests passing across the AN-1 + AN-2 stack.

## 10. Testing Philosophy

Carries over from AN-1's five rings, plus one new ring for Livewire:

1. **DTO / Enum** — type assertions only.
2. **Card builders** — unit-tested with hand-built `*ReportResult` fixtures. No DB. Same speed budget as AN-1 metric tests.
3. **Builders with DB** — integration test where the builder routes through a real `AnalyticsService`. Confirms wiring + the boundary contract.
4. **Livewire components** — `Livewire::test(ExecutionInsightCards::class, ['execution' => $exec])` → assert presence of expected card content, suppression states, authorization 403s.
5. **End-to-end** — HTTP test fetching the review page, asserting card titles appear in the rendered HTML.
6. **Non-causal language guard** — same forbidden-vocabulary scan as `SignalCorrelationReportTest`, applied to every Card DTO's `observation` field. Adding interpretive vocabulary anywhere in the insight layer fails CI.

## 11. Decisions of Record

These were ratified at the close of AN-2 design. Treat as load-bearing — revisit only with explicit cause.

| # | Decision | Rationale |
|---|---|---|
| 1 | **First surface: Execution Review.** Then historical replay → strategy pages → workflow reflection. | Highest-leverage trader feedback loop; validates the insight-card philosophy under real reflection conditions. |
| 2 | **Default baseline scope: same strategy + same symbol.** | Behavioral comparability without overfitting to a version or diluting with full history. |
| 3 | **Default baseline period: 90 days.** | 30 days too noisy; 90 stable but still operationally recent. |
| 4 | **Insufficient sample: show "Not enough data yet" with current n and required threshold.** Never silently hide. | Absence of data is meaningful trader feedback — encourages more journaling/reviewing to unlock cards. |
| 5 | **Defer insight surfacing telemetry.** No `insight.surfaced` workflow event yet. | YAGNI until insights prove integrated. Add later if perception-vs-reality analytics need it. |
| 6 | **Recompute on page load.** No caching, no snapshots. | Preserves AN-1 derive-on-read invariant. Correctness > optimization. |
| 7 | **Separate `app/Domain/Insights/` domain.** Distinct from `app/Domain/Analytics/`. | Analytics computes; Insights composes narrative context. Conceptual separation should be visible in the file tree. |

## 12. Future Considerations (out of AN-2)

- **AN-3 — charts.** Once cards prove they're not just dashboard theater, selective visualization on top of card data.
- **AN-3 — `insight.surfaced` workflow event.** Feeds back into perception-vs-reality analytics.
- **AN-4 — AI-generated card text.** Only after the descriptive baseline is structurally locked in. The non-causal language guard remains active.
- **Per-trader baseline customization** — let traders tune the baseline scope/period per card type if defaults don't fit.
- **Cards on group / batch level** — execution_groups can host their own insights (e.g. "this hedge group's net was X% vs your average paired-execution net").
