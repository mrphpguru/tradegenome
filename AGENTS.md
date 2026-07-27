# TradeGenome — Project Context

> Auto-loaded by Codex on any machine that has this repo. Keep it
> short and current — this file is the "what does Codex need to know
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
| `docs/SEED_LAYER.md` | **Canonical for the SD-1 seed substrate.** Read before adding a scenario, persona, fixture, or modifying the verifier. |
| `docs/CANONICAL_SCENARIOS.md` | Per-scenario behavioral specs — read before changing what a scenario asserts. |
| `docs/IMP-1_BROKER_IMPORT.md` | **Canonical for the IMP-1 Broker Import Workspace.** Read before touching `app/Domain/BrokerImport/` or changing how broker CSVs map onto executions. |
| `docs/IMP-2_CONTRACT_NOTE_IMPORT.md` | **Canonical for IMP-2 · Secure Contract Note Import (design complete, no code).** Read before adding PDF decryption, contract-note parsing, or fill-aggregation to `app/Domain/BrokerImport/`. |
| `docs/CAL-1A_PORTFOLIO_CALENDAR.md` | **Canonical for CAL-1A · Portfolio Calendar (design complete, no code).** Read before touching `app/Livewire/Calendar/`, adding a calendar query, or changing how the calendar surface integrates with `AnalyticsService`. |
| `docs/task.md` | The current phase brief — always check what phase is active before starting work |

## Current state (update when phase changes)

**OV-1 — Operational Validation** + **IMP-1 — Broker Import Workspace (shipped)** +
**CAL-1A — Portfolio Calendar (shipped).** Per `docs/task.md` (updated
2026-05-21): pause on infrastructure expansion. The architecture
foundation is strong enough; the primary risk is now overengineering
ahead of real usage. The next phase is **using the product as a
trader does** and discovering friction, not building more
infrastructure.

OV-1 surfaced two concrete frictions in quick succession: re-keying
broker fills (addressed by IMP-1, commit `1e9fcd4`) and the
trader-mental-model gap that "metric tables" can't bridge (addressed
by CAL-1A — calendar navigation surface over existing analytics data,
anchored on `closed_at` in user TZ, single new facade method on
`AnalyticsService`, no new tables, no rollup cache). Mounted at
`/admin/calendar`. CAL-1B (Strategy Calendar) explicitly deferred
until CAL-1A has been used in anger for a week.

Priority shifts:
- **Now**: daily trading walk-throughs, UX friction discovery,
  execution capture ergonomics, replay readability, journaling
  behavior, evidence upload behavior, mobile usage, workflow
  smoothness, trader emotional flow.
- **Deferred**: additional infrastructure abstractions, deeper
  migration mechanics (Phase 5 step 5b onwards), advanced
  orchestration, theoretical edge-case frameworks.

The validating question: *does the product genuinely help a trader
operate, reflect, and improve naturally?*

**Working in this phase means:** logging in as a seeded persona,
performing actual trader actions, noting where flow breaks, fixing
narrow real friction (not building new abstractions). Default to
small UI / copy / interaction fixes, not new domains. When in
doubt, ask whether a change addresses observed friction vs. imagined
future scale.

Seeds are live in dev DB (`php artisan seed:golden-set` shipped) — log in
as `carol@tradegenome.test` / `password` to operate against the
richest behavioral substrate.

Still load-bearing but paused: Phase 5 (Legacy Trades Cutover) step
5a is done, 5b onwards is deferred. The legacy fixtures shipped in
SD-1 Sprint 2 are ready when 5b resumes.

Two operational additions still load-bearing for Phase 5:
- **`MigrationFreezeGuard`** — service that blocks writes (execution edits, legacy trade creation, non-migrator replay calls) while a user is being migrated. Chokepoint methods throw `MigrationFrozenException`.
- **`WorkflowSmokeTest`** — automated post-migration check that runs the full plan → open → add leg → close → review → evidence → workspace render → insight render sequence inside a transaction that rolls back. Schema correctness alone isn't enough.

Recently shipped, newest first:
- **CAL-1A v2 shipped** — Group-aware day panel. `CalendarDay` gained `groupCount`. New `CalendarDayTradeCard` DTO + `TradeCardsForDay` query + `AnalyticsService::tradeCardsForDay()` facade. `DayDetailPanel` rewritten to render one card per trade idea (ExecutionGroup or standalone). New `GroupDetailView` Livewire component shows the full structure across all days with timeline strip + per-leg accordion + signals/journals/evidence rollups; replaces day-panel content with back-link (no route nav). Cell + monthly copy switches to `"N trades · M legs"` when any structure is multi-leg. **24 calendar tests total**, no schema changes.
- **CAL-1A v1 shipped** — Portfolio Calendar. Two DTOs (`CalendarDay`, `CalendarMonthResult`), one query (`DailyRollupsInMonth`), one report (`PortfolioCalendarReport`), one facade method (`AnalyticsService::portfolioCalendarMonth`). Two Livewire components (`PortfolioCalendar`, `DayDetailPanel`), one route (`/admin/calendar`), one sidebar entry. Vertical week-stack mobile layout via responsive Tailwind. Anchored on `closed_at` in user TZ, derive-on-read. CAL-1B (Strategy Calendar) explicitly deferred.
- **IMP-1 shipped** — Broker Import Workspace (commit `1e9fcd4`). Kotak Neo Positions CSV. Trader-driven row → trade composition. Maps onto `ExecutionGroup` (= "trade") → `StrategyExecution` (= "leg") → `TradeLeg` (= "fill"). One additive migration adds `import_batch_id` + `imported_from` to `strategy_executions` for traceability.
- **SD-1 Sprint 2** — DisciplinedScaler / OversizedPosition / StrategyEvolution / Legacy{Clean,Anomalous}Trader scenarios, EvidenceFixture + asset pack, ReplayIntegrityChecker, AnalyticsSnapshotTest, expanded verifier, `composer test:seeds` CI gate
- **SD-1 Sprint 1** — DeterministicClock, DeterministicUuid, ProvenanceRecorder, base fixture builders, AveragingLoserScenario, 5 personas, GoldenAnalyticalSet, 4 CLI commands, GoldenSetVerifier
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
- **`php artisan db:pull`** syncs production → local. One-time setup required on each machine:
  1. Set `DB_PULL_SSH_HOST/USER/PORT` to prod SSH credentials.
  2. Set `DB_PULL_REMOTE_DB_USER/PASS` to a MySQL user on prod with `mysql_native_password` (TCP auth — the `tradegenome` user is pre-configured for this).
  3. **SSH key auth is required** — `db:pull` uses OpenSSH `ssh` which cannot handle interactive password prompts. Generate a keypair (`ssh-keygen -t ed25519`) and install the public key on prod via plink: `plink -pw <PROD_SSH_PASS> root@<host> "cat >> ~/.ssh/authorized_keys" < ~/.ssh/id_ed25519.pub`. Then set `DB_PULL_SSH_KEY` to the private key path.
  4. **Binary paths MUST use forward slashes** — `.env` dotenv parser treats backslashes as escape sequences. Use `"E:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysql.exe"`, never `"E:\laragon\..."`.
  5. Run `php artisan db:pull`. It backs up local first, pulls append-only tables incrementally (by id watermark), full-reloads mutable tables, then runs local migrations.

## Testing

- `php artisan test` runs the suite.
- Test patterns vary by ring: pure unit tests on `Collection` fixtures for metric calculators; integration tests with `RefreshDatabase` for queries; `Livewire::test()` end-to-end for Livewire components.
- 10 tests fail at baseline — these are Laravel 12 → 13 upgrade fallout in `Auth/*`, `ProfileTest`, `ExecutionStateMachineTest` (Volt's `assertSeeVolt` macro and PHPUnit 12 dataProvider semantics). Not regressions — predate AN-1.
- Every analytics report and every insight surface has a **forbidden-vocabulary test guard**. Adding interpretive or judgmental language to a description / observation / title fails the build. Don't disable the guard; fix the language.

## How Codex should work in this repo

- **Always check `docs/task.md` first** when starting a session — it carries the current phase brief and any user replies.
- **Update `docs/task.md` references when phases change** — the active phase shifts more often than this file gets updated. Source of truth for "what's active right now" is `docs/task.md`, not this file.
- **Prefer extending existing DDD bounded contexts** under `app/Domain/<Context>/` over creating new top-level structure.
- **Default to writing no comments.** Add one only when the WHY is non-obvious (a hidden constraint, a subtle invariant, a workaround for a specific bug).
- **Memory store is per-machine** (lives outside the repo at `~/.Codex/projects/<encoded-path>/memory/`). When working on a new machine, this `AGENTS.md` plus `docs/*.md` are the durable context. Rebuild project-specific memory on each machine as needed; don't rely on it to travel.
