# TradeGenome — Strategy Intelligence Workspace (Phase SI-1)

> Canonical architecture reference for the strategy show page transformation.
> Read before touching `app/Livewire/Strategies/StrategyIntelligenceWorkspace.php`,
> `resources/views/livewire/strategies/strategy-intelligence-workspace.blade.php`,
> or `resources/views/admin/strategies/show.blade.php`.
> Builds on `docs/ANALYTICS_FOUNDATION.md` and `docs/INSIGHT_LAYER.md` — read those first.

## 1. Purpose & Scope

Phase SI-1 transforms each strategy show page from a static stats dump into a living operational intelligence object. The product question it answers:

> **"Is this strategy working — this month, this quarter, right now?"**

**SI-1 is a UI/presentation layer** over AN-1 (`AnalyticsService`) and AN-2 (`InsightService`). It adds no new analytics reports, no new database tables, and no new bounded domain contexts. The only backend addition is one DTO + one repository method for live operational state (open position counts, review debt).

**In scope for SI-1:**
- `StrategyOperationalStateData` DTO + `operationalStateForStrategy()` on `StrategyExecutionRepository`
- `StrategyIntelligenceWorkspace` Livewire component (parent, holds period-selection state)
- `strategy-intelligence-workspace.blade.php` template (period tabs, health strip, operational state, trades, behavioral overlay, recent lessons)
- Refactored `strategies/show.blade.php` to mount the workspace

**Explicitly out of scope for SI-1:**
- Charts (line/bar/area) — AN-3
- Custom date range picker — AN-3
- Cross-strategy comparison or peer benchmarking — single-tenant invariant holds
- New `Analytics/Reports/` classes — reuse existing via `AnalyticsService`
- `analytics_snapshots` — derive-on-read invariant from AN-1 §5 holds
- Unrealized P&L — requires live price feed, not available
- Notification/alert system — product coaching territory, out of scope
- Export/PDF — not a reporting tool

## 2. Architectural Overview

```
resources/views/admin/strategies/show.blade.php
└── @livewire('strategies.intelligence-workspace', ['strategy' => $strategy])
    │
    │  StrategyIntelligenceWorkspace (holds $selectedPeriod state)
    │  render() loads all data and passes to one Blade template
    │
    ├── AnalyticsService::outcomeBaseline()        → health metrics for period
    ├── AnalyticsService::signalCorrelation()      → behavioral overlay signal counts
    ├── StrategyExecutionRepository::operationalStateForStrategy() → live state
    ├── Direct ExecutionReview query               → recent lessons (3 reviews)
    ├── StrategyExecutionRepository::recentForStrategy() → trades table
    │
    └── @livewire('insights.strategy-evolution-panel')  (existing AN-2, unchanged)
        @livewire('strategies.publish-version-form')    (existing, unchanged)
        @livewire('strategies.quick-trade-form')        (existing, unchanged)
```

**Why one parent component, not multiple child Livewire components?**
The period selector must be shared state. If five panels independently managed period state, "select this month → everything responds" becomes impossible without inter-component events. One parent loads all data; Blade partials handle visual separation. This matches the `TraderWorkspace` pattern already in production.

## 3. Domain Additions

### `StrategyOperationalStateData` DTO

```
app/Domain/Execution/DTOs/StrategyOperationalStateData.php
```

```php
final readonly class StrategyOperationalStateData
{
    public function __construct(
        public int $openCount,         // status = 'open'
        public int $plannedCount,      // status = 'planned'
        public ?string $oldestOpenAt,  // earliest opened_at of any open execution
        public int $needsReviewCount,  // closed with no submitted/revised review
    ) {}
}
```

### `operationalStateForStrategy()` on `StrategyExecutionRepository`

Contract addition:
```php
public function operationalStateForStrategy(int $strategyId): StrategyOperationalStateData;
```

Implementation joins through `strategy_versions` (same pattern as `aggregatesForStrategy`).
`needsReviewCount` = closed executions left-joined on `execution_reviews` where `current_version_id IS NULL` (no submitted version).

**Note:** Unrealized P&L is intentionally absent — it requires a live price feed not available in SI-1.

## 4. Period System

Five tabs map directly to existing `PeriodFactory` methods:

| Tab | Factory method | Default? |
|---|---|---|
| Today | `$periodFactory->today($tz)` | |
| This Week | `$periodFactory->thisWeek($tz)` | |
| This Month | `$periodFactory->thisMonth($tz)` | ✅ yes |
| This Quarter | `$periodFactory->thisQuarter($tz)` | |
| This Year | `$periodFactory->lastNDays(365, $tz)` | |

All periods use `closed_at` as the anchor (outcome metrics). The operational state panel is always live and period-independent. The user timezone comes from `users.timezone` (default `Asia/Kolkata`).

## 5. Page Layout

```
┌─────────────────────────────────────────────────────────────┐
│ Strategy header (name, version badge, breadcrumb)           │
│ [Period tabs: Today | Week | Month | Quarter | Year]        │
├─────────────────────────────────────────────────────────────┤
│ Strategy Health Panel (for selected period)                 │
│ P&L · Expectancy · Avg R · Win Rate · Execution Count       │
├─────────────────────────────────────────────────────────────┤
│ Active Operational State (always live, no period)           │
│ Open positions · Planned · Oldest open · Needs review       │
├─────────────────────┬───────────────────────────────────────┤
│ LEFT (2/3 width)    │ RIGHT (1/3 width)                     │
│                     │                                       │
│ Quick trade form    │ Strategy Rules (existing)             │
│                     │ Versions (existing)                   │
│ Recent Trades       │ Evolution Panel (AN-2, existing)      │
│ (10 rows)           │ Publish Version Form (existing)       │
│                     │                                       │
│ Behavioral Overlay  │                                       │
│ (collapsible)       │                                       │
├─────────────────────┴───────────────────────────────────────┤
│ Recent Lessons (full width)                                 │
│ Last 3 submitted reviews → execution links                  │
└─────────────────────────────────────────────────────────────┘
```

### Progressive disclosure tiers

| Tier | Content | Default state |
|---|---|---|
| **Immediate** | Period tabs, health strip, operational state | Always visible |
| **Present** | Quick-trade form, trades table, sidebar | Always visible |
| **Intent** | Behavioral overlay | Collapsed |
| **Reflective** | Recent lessons, evolution panel | Below fold |

## 6. Health Metrics Strip

Sourced from `AnalyticsService::outcomeBaseline(period, scope)`:

| Metric | Field | Display note |
|---|---|---|
| Realized P&L | Aggregated from queries | Sum for closed in period |
| Expectancy | `health.expectancy.value` | Key "is this working?" metric |
| Avg R | `health.averageR.value` | Blank if no R values recorded |
| Win Rate | `health.winRate.value` | Always show n= count |
| Execution Count | `health.sampleSize` | Drives the n= labels |

When `sampleSize < 3`, individual metrics show `—` rather than misleading numbers. The count is always shown even at n=1 — absence of data is meaningful.

**Note:** `OutcomeBaselineResult` does not include total P&L or drawdown as fields directly — the workspace derives trade count from `sampleSize`. Drawdown (if wanted) would need a new `AnalyticsService` method. For SI-1: show expectancy, avg R, win rate, and count. Keep the strip minimal.

## 7. Behavioral Overlay

Sources `AnalyticsService::signalCorrelation(period, scope)` and reads `cohort.matching.sampleSize` from each `SignalCorrelationReportRow` to get the count of executions with that signal type.

**Rules:**
- Show signal label + count only: "Averaged Loser — 4×"
- No correlation outcomes (those live on execution review insight cards)
- Collapsed by default using Alpine.js `x-show`/`x-data` — no Livewire roundtrip to expand
- If `sampleSize === 0` for all signals: section shows "No behavioral signals detected in this period" (still collapsed)
- Forbidden vocabulary applies to all copy on this surface

## 8. Recent Lessons

Reads last 3 `ExecutionReview` records for the strategy where `status IN ('submitted', 'revised')`, ordered by `last_submitted_at DESC`. Links to execution workspace.

No "not enough data" state — if zero reviews, the section is absent (unlike insight cards, which always render their absence state).

## 9. What the Workspace Preserves / Does Not Touch

- `StrategyEvolutionPanel` (AN-2) — mounted as `@livewire` inside the workspace template, unchanged
- `PublishVersionForm` — mounted as `@livewire` in the sidebar, unchanged
- `QuickTradeForm` — mounted as `@livewire` in the left column, unchanged
- All AN-1 analytics reports — read-only consumers, no changes
- All AN-2 insight surfaces — unchanged
- Forbidden-vocabulary guard — applies to all new user-facing strings
- `user_id` scoping invariant — maintained in new repo method

## 10. Implementation Sequencing

| Step | Deliverable | Status |
|---|---|---|
| 0 | This document accepted | ✅ |
| 1 | `StrategyOperationalStateData` DTO | ✅ shipped 2026-05-20 |
| 2 | `operationalStateForStrategy()` on contract + Eloquent impl | ✅ shipped 2026-05-20 |
| 3 | `StrategyIntelligenceWorkspace` Livewire component | ✅ shipped 2026-05-20 |
| 4 | `strategy-intelligence-workspace.blade.php` template | ✅ shipped 2026-05-20 |
| 5 | `strategies/show.blade.php` refactored to mount workspace | ✅ shipped 2026-05-20 |

## 11. Decisions of Record

| # | Decision | Rationale |
|---|---|---|
| 1 | **SI-1 is a UI layer, not a new analytics layer.** No new `Analytics/Reports/` classes. | AN-1 already computes everything needed. Adding reports for convenience creates an unmaintained shadow layer. |
| 2 | **One parent Livewire component, not multiple children.** | Period state must be shared. Child Livewire components can't easily share parent state without event wiring that adds complexity without benefit. |
| 3 | **Default period: This Month.** | Operational cadence is monthly. Week is too volatile; quarter too long for "how is it going right now." |
| 4 | **No unrealized P&L in SI-1.** | Requires live price feed. Computing against `planned_entry` gives a meaningless static number. Deferred to whenever a price feed integration ships. |
| 5 | **No charts in SI-1.** | Text-based metrics with clear periods answer the trader's question faster than charts that require visual interpretation. Charts are AN-3. |
| 6 | **Behavioral overlay collapsed by default.** | Diagnostic, not operational. Trader expands when they want it — not every page view needs it. |
| 7 | **This document is canonical.** Lives at `docs/strategy-lab/STRATEGY_INTELLIGENCE.md`. | Architectural continuity across contributors and AI phases. |
