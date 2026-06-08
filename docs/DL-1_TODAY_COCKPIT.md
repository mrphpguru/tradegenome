# TradeGenome — Today Cockpit & Preparation Context (Phase DL-1)

> Canonical for DL-1. The first slice of the **front half** of the daily loop
> (prepare → plan), the missing complement to the back half (capture → review →
> learn). Read with `TRADEGENOME_TRADER_LIFECYCLE_ROADMAP.md` §2-4 (Arc 1, Tier
> A) — this is roadmap **Phase 2 (Market Preparation)** + **Phase 5 (Trade
> Planning)**, assembled into one `/admin/today` cockpit.

## 1. Purpose

Give the trader somewhere to **plan the day before the trade**, and one screen
that shows the whole day — morning plan, live positions, evening review, trailing
process snapshot — with the calendar as across-days memory. No external data, no
AI, no new analytics: derive-on-read over data we already have. The differentiated
pre-trade value is **the trader's own analysed history surfaced at planning time**
(per-plan trailing outcome baseline), not a market-data screen every broker app
already has.

## 2. What shipped

**New bounded context `app/Domain/Preparation/`:**

| Piece | File(s) |
|---|---|
| Enums | `MarketBias` (Bullish/Bearish/Neutral), `ScenarioType` (Bullish/Bearish/NoTrade = the A/B/C branches) |
| Models | `DailyPreparation` (1 per user per trading day) → `TradePlan` (per instrument/idea, optional `strategy_version_id`) → `TradePlanScenario` (A/B/C, with entry/stop/target + derived `riskReward()`) |
| DTOs | `DailyPreparationData`, `TradePlanData`, `ScenarioData`, `TodayCockpitData` (read view-model) |
| Repository | `PreparationRepository` contract + `EloquentPreparationRepository` (every method scopes by `user_id`) |
| Services | `PreparationService` (writes), `TodayCockpitAssembler` (read assembly — the integration hub) |

**Surface:** `/admin/today` route → `App\Livewire\Today\TodayCockpit` →
`livewire/today/today-cockpit.blade.php`. Nav entry added (desktop + responsive),
alongside a new Calendar link.

**Storage (4 migrations):** `daily_preparations`, `trade_plans`,
`trade_plan_scenarios`, and an additive nullable `trade_plan_id` on
`strategy_executions` (the plan → outcome bridge; nullable because legacy/imported
executions have no plan).

## 3. How it connects to existing modules

`TodayCockpitAssembler` is the one place the four loop "moments" are stitched
together — read-only, every write still goes through the existing lifecycle:

| Moment | Source context | What it reads |
|---|---|---|
| **Morning** | Preparation | the day's `DailyPreparation` + `TradePlan`s + `TradePlanScenario`s |
| Pre-trade intel | **Analytics** | per-plan `AnalyticsService::outcomeBaseline()` for the plan's strategy (trailing 90d) — descriptive, gated `n≥5` |
| **Live** | Execution | open + planned `StrategyExecution`s |
| **Evening** | Execution + Review + Journal + AI | today's closed executions, review/journal state, `AiInsight` badge, latest lesson, day realized P&L |
| **Periodic** | Analytics | trailing-90d `outcomeBaseline` snapshot + link to the calendar |

## 4. Invariants honoured

- **Analytics stays read-only / derive-on-read.** The cockpit only *consumes*
  `AnalyticsService`; it adds no metric, query, or table to the analytics layer.
- **Descriptive, never prescriptive.** Pre-trade intel states the trader's own
  history with sample size; it never says "skip" or "take". Insufficient sample →
  explicit "Not enough data yet (n=X, need 5)".
- **Single-tenant.** Every repository method and every plan/scenario mutation is
  scoped by `user_id`; cross-user delete is impossible (tested).
- **bcmath truncates.** `TradePlanScenario::riskReward()` truncates to 2 dp.
- **Single Livewire root element.** The cockpit blade has one stable root `<div>`.

## 4a. Plan → execution link (wired)

The `trade_plan_id` bridge is live end-to-end:

- `ExecutionPlanData` carries an optional `tradePlanId` (preserved across
  `withGroup()`), so it flows through the normal `ExecutionService::plan` →
  `PlanExecutionAction` → repository `create()` path onto the execution row.
- `PlanExecutionForm` gained a deep-linkable `?plan=` (`#[Url(as: 'plan')]`)
  picker of the trader's recent plans (`PreparationRepository::recentPlansForUser`).
  Selecting one **prefills** symbol, market, strategy version, and entry/stop/target
  from the plan's first priced scenario. Ownership is re-resolved server-side in
  `plan()` — a foreign/missing id silently links nothing and leaks no data.
- The cockpit closes the loop visually: each plan shows a **"Plan a trade →"**
  link (to `executions.create?plan=<id>`) and lists the **executions taken against
  it** with status + realized P&L (the plan→outcome bridge).

Tests: `tests/Feature/Livewire/Executions/PlanExecutionFormPlanLinkTest.php` (3) —
prefill on mount, link persisted on plan, foreign id never linked.

## 4b. Morning Plan-vs-Outcome panel (in the replay)

The REF-1A replay workspace now shows a **"Morning plan vs outcome"** section
above the existing per-leg "Plan vs outcome". It pairs the linked Preparation
plan with the realized result:

- New `ReplayTradePlanComparison` DTO + a builder on `ReplayWorkspaceForTrade`
  (`tradePlanComparison()`), added to the `ReplayWorkspace` DTO. Eager-loads
  `tradePlan.scenarios` + `tradePlan.dailyPreparation`.
- States the morning **bias, conviction, the scenario you traded** (the priced
  scenario whose entry is closest to your actual fill, else the bias-matching
  one), its **planned entry/stop/target and reward:risk**, beside the **actual
  entry, realized R, and realized P&L**. Null when no execution in the replay is
  plan-linked. Descriptive only — states both sides, never scores the gap (passes
  the replay forbidden-vocabulary guard).
- Surfaced in `GroupDetailView` (the calendar day-panel replay) via
  `livewire/calendar/group-detail-view.blade.php`.

Tests: `ReplayWorkspaceForTradeTest` gained 2 (paired plan↔outcome incl. nearest-
scenario selection; null when unlinked) — 10 total.

## 4c. Daily process scorecard (DL-4, shipped)

Roadmap Phase 9 — process quality, not P&L. Derive-on-read, **no table**.

- `DailyScorecard` + `ScorecardDimension` DTOs; `DailyScorecardBuilder` service;
  added to `TodayCockpitData` and rendered as the first cockpit section.
- Five dimensions, each a process-completion ratio over facts that already exist:
  **Preparation** (bias + plan + scenario captured), **Plan linkage** (trades taken
  against a written plan), **Risk plan** (trades carrying a defined stop), **Plan
  adherence** (reviewed trades marked plan-followed), **Reflection** (closed trades
  with a review or journal). A dimension reads **N/A** when it doesn't apply (e.g.
  adherence on a day with no reviewed trades) and is excluded from the overall.
- `overall` = **truncated** mean of applicable dimensions (66, not 67). Copy states
  counts only — no judgement; passes a forbidden-vocabulary guard
  (`TodayCockpitTest::test_cockpit_copy_uses_only_descriptive_vocabulary`).
- Tests: `DailyScorecardBuilderTest` (3 — prep-only N/A handling, fully-dressed
  100, partial-day truncation) + 2 cockpit render/vocab tests.

**Demo:** `php artisan today:seed-demo <email>` provisions a populated "today"
(prep → plan → scenario → plan-linked reviewed trade → journal) for any user so
the cockpit + scorecard light up end-to-end. Idempotent per day.

## 4d. Pre-trade checklist + readiness (DL-3, shipped)

Roadmap Phase 6 — a per-execution pre-trade checklist with a 0–100 readiness score.

- `execution_checklists` table (one row per `strategy_execution_id`, unique). Five
  fixed boolean items (`ExecutionChecklist::ITEMS`: bias confirmed, trend confirmed,
  liquidity identified, risk calculated, position size valid) + notes. `readiness()`
  = truncated share confirmed (3 of 5 = 60).
- `ExecutionChecklist` model (`checklist()` HasOne on `StrategyExecution`),
  `ChecklistData` DTO, repository `findChecklistForExecution`/`upsertChecklist`,
  `PreparationService::saveChecklist`.
- `App\Livewire\Executions\ExecutionChecklistForm` — self-contained, ownership-scoped,
  **auto-saves on each toggle**, shows live readiness. Embedded per open/planned trade
  in the cockpit's Live section (nested Livewire, keyed).
- Feeds the scorecard: a sixth **Readiness** dimension = average checklist readiness
  across the day's checklisted trades (N/A when none carry a checklist).
- Tests: `ExecutionChecklistFormTest` (3 — auto-save+readiness, rehydrate, foreign-
  execution blocked), `DailyScorecardBuilderTest` +2 (readiness dimension), cockpit
  nested-render test.

## 4e. Robustness fix — zero-quantity legs

`LegMatchingEngine` now **skips** zero-quantity legs (a zero-size fill carries no
position) instead of throwing, so a single stray leg can't 500 the review/replay
surfaces; negative quantities still throw. Found via a real bad row (exec 52's empty
exit leg). Locked by `tests/Unit/Domain/Execution/Metrics/LegMatchingEngineZeroLegTest.php` (3).

## 5. Deliberately NOT in DL-1 (next slices)
- **Auto-filled market context** (key levels, spot, OI/PCR) — Tier B, needs the
  SmartAPI **Trading key** ([[project-smartapi-key-scope]]); fields are manual now
  and the cockpit gates missing tiles with the "not captured yet" pattern.
- **MFE/MAE on the outcome side** (how far in favour / against before exit) —
  needs intraday price (Tier B / SA-3). The Plan-vs-Outcome panel (§4b) is built;
  this would deepen its "outcome" column once market data lands.

## 6. Tests

- `tests/Feature/Domain/Preparation/PreparationServiceTest.php` (5) — idempotent
  upsert by (user, date), find-or-start, plan/scenario persistence, RR truncation,
  user-scoped lookup.
- `tests/Feature/Livewire/Today/TodayCockpitTest.php` (7) — render + today default,
  prep save + watchlist normalization, confidence scale validation, plan→scenario→
  remove flow, symbol-required, evening closed-P&L, cross-user delete blocked.

All 12 green; full suite shows no new regressions (the one failing
`ExecutionStateMachineTest` is pre-existing PHPUnit-12 dataProvider fallout).
