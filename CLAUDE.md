# TradeGenome — Project Context

> Auto-loaded by Claude Code on any machine that has this repo. Keep it
> short and current — this file is the "what does Claude need to know
> the moment it walks into this repo" briefing. Detail lives in `docs/`.

## What this is

TradeGenome is an AI-powered trading-intelligence platform for retail and
semi-professional traders on MCX, NSE, crypto, and forex. The product
proposition is "your trading DNA, decoded" — turning a trader's own
execution history into behavioral pattern detection and reflective
learning loops.

**Tech**: Laravel 13 (PHP 8.3), Livewire 3 (^3.6.4), AdminLTE 3 shell with
Tailwind on top, MySQL 8. Python FastAPI AI sidecar planned but not built.
Single-tenant, pre-PMF, optimising for validation speed.

## Read these docs before making non-trivial changes

The `docs/` folder is the canonical source of truth. There is no README.

| Doc | When to read |
|---|---|
| `docs/PRODUCT_VISION.md` | Anything touching product positioning, user persona, monetisation, module scope |
| `docs/SYSTEM_ARCHITECTURE.md` | High-level architecture, domain layout, queue/event design |
| `docs/CODING_STANDARDS.md` | Before writing new domain code — DTOs, Actions, Services, Repositories, Enums, Livewire, validation, naming |
| `docs/DATABASE_DESIGN.md` | Schema design, indexes, FK relationships |
| `docs/ROADMAP.md` | Phase planning, anti-patterns list, tech-debt watchlist |
| `docs/WORKFLOW_INSTRUMENTATION.md` | `workflow_events` table — what's tracked vs deliberately not tracked |
| `docs/ANALYTICS_FOUNDATION.md` | **Canonical for the AN-1 analytics layer.** Read before adding any metric, query, or report. |
| `docs/INSIGHT_LAYER.md` | **Canonical for the AN-2 insight surfaces.** Read before adding any card, builder, or embedded analytical surface. |
| `docs/LEGACY_CUTOVER.md` | **Canonical for Phase 5.** Read before touching `app/Domain/Migration/`, legacy `trades`, or anything that affects write chokepoints (migration-freeze mode). |
| `docs/task.md` | The current phase brief — always check what phase is active before starting work |

## Current state (update when phase changes)

**Phase 5 — Legacy Trades Cutover & Operational Consolidation.** Design
ratified; step 5a (provisioning + dry-run CLI) in progress. Goal:
collapse the legacy `trades` flat-log onto the modern
`strategy_executions` + `trade_legs` model. One-by-one per-user cutover
with manual sign-off; 30-day grace period before dropping legacy tables.
See `docs/LEGACY_CUTOVER.md` for the canonical architecture, sequencing
(5a–5h), and 10 decisions of record.

Two operational additions in Phase 5 worth knowing about:
- **`MigrationFreezeGuard`** — service that blocks writes (execution edits, legacy trade creation, non-migrator replay calls) while a user is being migrated. Chokepoint methods throw `MigrationFrozenException`.
- **`WorkflowSmokeTest`** — automated post-migration check that runs the full plan → open → add leg → close → review → evidence → workspace render → insight render sequence inside a transaction that rolls back. Schema correctness alone isn't enough.

Recently shipped, newest first:
- **AN-2** — Contextual Insight Layer (4 surfaces, ~9 cards, ~9 builders, 4 mount points) — 214 tests
- **AN-1** — Behavioral Analytics Foundation (5 reports + facade + CLI)
- **Phase E-1** — Execution evidence / screenshots
- **Phase UX-2** — Execution Review form
- **Phase U-1** — Workflow instrumentation (`workflow_events`)

## Load-bearing invariants (do NOT violate)

These rules are enforced by tests. Breaking them fails CI.

**Analytics + Insights layer**:
- **Analytics is read-only.** No writes, no events fired, no mutations.
- **Derive-on-read.** No `analytics_snapshots` table yet. No caching. No snapshots.
- **Insights consume `AnalyticsService` ONLY.** If you need new data, extend the facade — never bypass to queries or models.
- **Cohort splits, never statistical correlation coefficients.** Sample sizes always prominent.
- **Insufficient sample → explicit "Not enough data yet (n=X, need Y)" copy** — never silently hidden (except single-version strategy pages, where there is genuinely nothing to evolve).
- **Descriptive language only, never causal or interpretive.** Every report and every insight surface has a forbidden-vocabulary test guard. Adding `causes`, `because`, `should`, `bad`, `aggressive`, `disciplined`, `tend`, `habit`, etc. fails the build. Surface 4 (Workflow Reflection) has the strictest list — surveillance and trait-language words are also forbidden there.
- **Self-exclusion structural** for per-execution insight cards: baseline period ends at `execution.closed_at` (exclusive). The target trade is excluded by construction; no "exclude this id" filter needed.
- **Per-surface baseline windows** are allowed and in production: 90 days (per-execution), 365 days (per-strategy), 7 days (workflow rhythm). Constants live on per-surface `*BaselineFactory` classes.

**Execution lifecycle**:
- **`ExecutionLifecycleOrchestrator` is the only legitimate cause of `realized_pnl` / `realized_r` mutation.** Replay is idempotent and deterministic. If it changes a previously-closed execution's outcome (e.g. after a leg edit), it fires an `execution.replay_mutated` workflow event with before/after context — that's the audit trail.
- **State machines for finance state changes** — never raw status assignment.

**Workflow events**:
- **`WorkflowEventRecorder::EVENTS` is an explicit allowlist.** Unknown event types are silently dropped. Adding a new event type means adding it to that constant.
- **`subject_type` on `workflow_events` stores a logical alias** (`'execution'`, `'journal'`), never the model FQN. Tests querying events must use the short name.

**General**:
- **All repository queries scope by `user_id`** — single-tenant invariant.
- **bcmath truncates, never rounds.** `2/3` at 4 dp is `0.6666` not `0.6667`. Tests assert truncation, not rounding.
- **Livewire 3 component blades MUST have a single root element**, even when conditional rendering inside might produce nothing. Wrap in a stable `<div>` root or Livewire throws `RootTagMissingFromViewException`.
- **Laravel 13 idioms preferred** — the project was upgraded from 12 → 13 on 2026-05-16. v12-era guidance from search results often won't apply.

## Local development

- **Windows + Laragon** is the primary dev setup. Shell is PowerShell (not bash) — `$null` not `/dev/null`, `$env:VAR` not `$VAR`, backtick line continuations. The Bash tool is also available for POSIX scripts.
- **`composer dev`** runs the full stack concurrently: `php artisan serve` + `queue:listen` + `pail` (log viewer) + `npm run dev` (Vite HMR).
- **Queue / cache / session** use the `database` driver in dev (zero external deps). Redis is the production target — don't switch in dev without being asked.
- **MySQL 8** for app data. **SQLite in-memory** for tests (configured in `phpunit.xml`).

## Testing

- `php artisan test` runs the suite.
- Test patterns vary by ring: pure unit tests on `Collection` fixtures for metric calculators; integration tests with `RefreshDatabase` for queries; `Livewire::test()` end-to-end for Livewire components.
- 10 tests fail at baseline — these are Laravel 12 → 13 upgrade fallout in `Auth/*`, `ProfileTest`, `ExecutionStateMachineTest` (Volt's `assertSeeVolt` macro and PHPUnit 12 dataProvider semantics). Not regressions — predate AN-1.
- Every analytics report and every insight surface has a **forbidden-vocabulary test guard**. Adding interpretive or judgmental language to a description / observation / title fails the build. Don't disable the guard; fix the language.

## How Claude should work in this repo

- **Always check `docs/task.md` first** when starting a session — it carries the current phase brief and any user replies.
- **Update `docs/task.md` references when phases change** — the active phase shifts more often than this file gets updated. Source of truth for "what's active right now" is `docs/task.md`, not this file.
- **Prefer extending existing DDD bounded contexts** under `app/Domain/<Context>/` over creating new top-level structure.
- **Default to writing no comments.** Add one only when the WHY is non-obvious (a hidden constraint, a subtle invariant, a workaround for a specific bug).
- **Memory store is per-machine** (lives outside the repo at `~/.claude/projects/<encoded-path>/memory/`). When working on a new machine, this `CLAUDE.md` plus `docs/*.md` are the durable context. Rebuild project-specific memory on each machine as needed; don't rely on it to travel.
