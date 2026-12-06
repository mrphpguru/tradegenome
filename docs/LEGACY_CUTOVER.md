# TradeGenome — Legacy Trades Cutover (Phase 5)

> Canonical architecture reference for the legacy-trades-to-modern-executions
> consolidation. Owned by the `Migration` domain (time-limited; deleted in
> step 5d once cutover is durable).
> Builds on `docs/SYSTEM_ARCHITECTURE.md`, `docs/DATABASE_DESIGN.md`,
> `docs/ANALYTICS_FOUNDATION.md`, `docs/INSIGHT_LAYER.md`.

## 1. Purpose & Scope

The legacy `trades` table is a flat, single-row-per-trade log from Phase 1.
The modern `strategy_executions` + `trade_legs` model is multi-table,
state-machine-enforced, replay-aware, behavior-aware, cognition-aware,
analytics-aware, and workflow-aware. Coexistence has reached its
expiration date: it splits operational mental model, complicates
analytics, and creates two surfaces for the same intent.

**Phase 5 collapses everything onto the modern path.**

**In scope**:
- One-shot per-user migration of `trades` → `strategy_executions` + `trade_legs`
- Repointing `trade_screenshots` → `execution_evidence`
- Removing legacy code surface (routes, Livewire, views, domain code, policy registrations)
- Two operational additions: **migration-freeze mode** + **per-user workflow smoke test**
- Three operational-hardening tracks (see §10)

**Out of scope**:
- New trader-facing UX
- New analytics or insight surfaces (defer to AN-3+)
- Reverse migration from modern → legacy (the legacy schema is too lossy)

## 2. Architectural Overview

This is **domain consolidation**, not just data migration. Four
shutdowns happen in parallel:

| Axis | Today | After Phase 5 |
|---|---|---|
| **Data** | `trades` + `trade_screenshots` + modern tables | Only modern tables (legacy dropped after grace period) |
| **Routes** | `/admin/trades/*` + `/admin/executions/*` | Only `/admin/executions/*`; legacy URLs 301-redirect silently |
| **Sidebar** | "Trades (legacy)" + "Executions" | Only "Executions" |
| **Domain code** | `app/Domain/Trades/` + `app/Domain/Media/TradeScreenshot*` | Removed; `Domain/Trades/Enums/Market` preserved (shared) |

**New time-limited domain**: `app/Domain/Migration/`. Exists for Phase 5
only — deleted in step 5d once cutover is durable. Contains:
- `LegacyStrategyProvisioner` — ensures the per-user "Legacy Trades" strategy + v1 exists
- `MigrationPlanCalculator` — computes per-trade transform plans (dry-run)
- `LegacyTradeMigrator` — performs the actual write inside a transaction
- `LegacyTradeReconciler` — replays migrated executions and validates against legacy pnl
- `MigrationFreezeGuard` — global flag-checking service (see §7)
- `WorkflowSmokeTest` — automated per-user post-migration validation (see §8)
- CLI commands (see §6)

**Persistent audit table**: `legacy_trade_migrations` — maps every
legacy trade to its new execution. Kept forever as the audit log.

**Temporary backup tables**: `trades_backup`, `trade_screenshots_backup`.
Snapshot before any writes. Dropped after the 30-day grace period.

## 3. Migration Sequencing (5a–5f)

Six steps. Independent. Each verifiable on its own.

**5a — Provisioning + dry-run** *(ships first)*
- `legacy_trade_migrations` table created (mapping is needed before any write)
- `app/Domain/Migration/` skeleton
- `LegacyStrategyProvisioner` — auto-creates "Legacy Trades" strategy + v1 per user
- `MigrationPlanCalculator` — computes per-trade transform plans
- CLI: `migration:provision-strategies`, `migration:dry-run [--user=N]`
- NO WRITES from dry-run

**5b — Anomaly resolution gate**
- Run dry-run against every user
- Halt if any user shows anomalies (status mismatch, qty=0, missing timestamps, direction-vs-pnl disagreement)
- Resolve manually (data fix in legacy `trades`, or adjust migrator for the edge case)
- This is the **strict anomaly halt** — corrupted historical semantics would contaminate analytics, cohorts, insights, and replay forever

**5c — Per-user migration (transactional)**
- `MigrationFreezeGuard` activated for the user being migrated (see §7)
- `LegacyTradeMigrator` runs in a single DB transaction:
  - For each legacy trade: create `strategy_executions` + entry/exit `trade_legs`
  - Write `realized_pnl` directly from legacy.pnl (do NOT call `replay()` here — that would overwrite)
  - Record `legacy_trade_migrations` mapping
- Commit. On failure, rollback this user only.
- Freeze released after step 5e validates

**5d — Screenshot repointing**
- For each `trade_screenshots` row → look up mapped execution_id → create `execution_evidence` row at the same file path → delete `trade_screenshots` row
- Category default: `setup`
- No file move — paths preserved

**5e — Replay validation**
- `LegacyTradeReconciler` calls `ExecutionLifecycleOrchestrator::replay()` once per migrated execution
- Compare recomputed `realized_pnl` against legacy-preserved value within tolerance (≤ 0.01)
- Discrepancies > tolerance → STOP, do not proceed to 5f
- `execution.replay_mutated` event suppressed during this replay (see §9)
- Updates `legacy_trade_migrations.validated_at` + `replay_pnl_diff`

**5f — Workflow smoke test + freeze release**
- `WorkflowSmokeTest` runs against the migrated user (see §8)
- All asserts green → release migration freeze for this user
- Proceed to next user

**5g — Code surface removal** *(after all users complete)*
- One PR per surface for reviewability
- Drop routes → 301-redirect setup
- Drop `app/Livewire/Trades/*` + `resources/views/admin/trades/*`
- Drop `app/Domain/Trades/` (except `Enums/Market`)
- Drop `app/Domain/Media/TradeScreenshot*`
- Sidebar entry removed
- `TradePolicy` deleted; `Gate::policy(Trade::class)` line removed

**5h — Grace period + final cleanup** *(30 days after 5g)*
- Drop `trades`, `trade_screenshots`, `trades_backup`, `trade_screenshots_backup`
- Drop the `app/Domain/Migration/` time-limited domain
- Mark Phase 5 complete in roadmap

## 4. Cutover Strategy (one-by-one, manual go-ahead)

**Per-user one-shot, deliberate progression.** The user's brief is
explicit: this migration optimises for **confidence and correctness**,
not throughput. Single-tenant means the user count is small enough that
manual progression is reasonable and the right tradeoff.

Operational rhythm:
1. Dry-run for every user → resolve all anomalies before any writes
2. Migrate user A → validate → smoke-test → manual sign-off
3. Migrate user B → validate → smoke-test → manual sign-off
4. ...until all users migrated
5. Then ship 5g code-removal PRs
6. After 30 days, ship 5h cleanup

**No live coexistence.** During each user's migration window, the
freeze prevents any write to their legacy or modern trade surfaces.
Outside that window, the legacy surface either still works (pre-migration)
or 301-redirects (post-5g).

## 5. Coexistence Shutdown

After step 5g:

```
URL                              Today                       After 5g
/admin/trades                    Livewire TradeIndex          301 → /admin/executions  (silent)
/admin/trades/create             Livewire TradeForm           301 → /admin/executions/create  (silent)
/admin/trades/{trade}            view('admin.trades.show')    301 → /admin/executions  (silent)
```

Silent redirect — no "this trade migrated to ID #X" banner. The
mapping table answers that question if anyone ever asks; banner
becomes UX residue after the first week.

Sidebar AdminLTE entry for "Trades (legacy)" is removed. `TradePolicy`
is deleted. The `Gate::policy(Trade::class, TradePolicy::class)` line
disappears from `AppServiceProvider`.

## 6. Validation / Reconciliation CLI

```
php artisan migration:provision-strategies
    Ensures every user with ≥1 legacy trade has a "Legacy Trades" strategy + v1.
    Idempotent. Safe to re-run.

php artisan migration:dry-run [--user=N]
    NO WRITES. Outputs per-trade diff sheet + anomaly list.
    Exit code non-zero if anomalies present.

php artisan migration:migrate --user=N --confirm
    Migrates one user inside a transaction. --confirm guard prevents accidents.
    Auto-enters freeze mode for the user. Releases after smoke test passes.

php artisan migration:validate [--user=N]
    Replays every migrated execution, compares to legacy pnl, reports diffs.
    Exit 0 only when all match within 0.01 tolerance.

php artisan migration:smoke-test --user=N
    Automated workflow validation (see §8). Cleanup after itself.

php artisan migration:rollback --user=N --confirm
    Uses mapping table to delete migrated executions and restore from backup.

php artisan migration:status
    Per-user summary: not_started / dry_run_clean / migrated / validated / smoke_tested / completed
```

## 7. Migration-Freeze Mode

**Critical addition from the brief.** During a user's active migration
window, the system must refuse:
- Execution edits (open/close/add_leg/cancel/abandon)
- New legacy trade creation
- `ExecutionLifecycleOrchestrator::replay()` invocations from non-migrator paths
- Background lifecycle jobs (none exist today, but the door is closed)

Implementation:
- `MigrationFreezeGuard` service with `isActiveForUser(int $userId): bool`
- Flag stored in a `migration_freezes` table (one row per active freeze, `user_id` + `started_at` + `reason`)
- Chokepoint enforcement:
  - `ExecutionService::plan/open/addLeg/close/cancel/abandon/recordTrade` — call guard, throw `MigrationFrozenException` if active
  - `ExecutionLifecycleOrchestrator::replay` — accept an optional `bypassFreeze` flag (used by the migrator) and throw otherwise
  - Legacy `Trade` create paths — same guard
- Frontend: Livewire components catch `MigrationFrozenException` and show a clear "Migration in progress — please wait" panel
- Freeze auto-releases on smoke-test pass; manual release via `migration:release-freeze --user=N`

The freeze is the operational equivalent of the schema invariant — it
prevents the trader from creating any state that could diverge from the
migration's view of their data during the cutover.

## 8. Workflow Smoke Test

**Second critical addition from the brief.** Schema reconciliation
(step 5e) proves the data is correct. The smoke test proves the trader
can actually USE the system after migration without surprises.

`WorkflowSmokeTest::run(User $user)` performs (inside a transaction that
rolls back at the end):
1. **Plan execution** — create a planned execution via `ExecutionService::plan` on the user's "Legacy Trades" strategy
2. **Open execution** — record the entry leg
3. **Add a scale-in leg** — exercise the `addLeg` action
4. **Close execution** — record the exit leg, verify status → Closed
5. **Verify replay** — assert `realized_pnl` and `realized_r` computed correctly
6. **Submit a review** — call `SubmitExecutionReviewAction` with realistic data
7. **Upload evidence** — create an `ExecutionEvidence` row (use a fake image)
8. **Render workspace** — invoke `ExecutionWorkspace::render` and assert HTML contains key markers
9. **Render insight cards** — invoke `InsightService::forExecutionReview` and assert the 3 cards render
10. **Render review form** — invoke `ExecutionReviewForm::render` and assert no exceptions
11. **Render strategy panel** — invoke `InsightService::forStrategyShow` on Legacy Trades strategy → expect 0 cards (single version), but call must succeed
12. **Render workflow rhythm** — invoke `InsightService::forWorkflowReflection` and assert 3 cards always appear

Each step asserts the absence of exceptions + presence of expected
content. Failure halts the migration's "completed" status and surfaces
the failing step.

**Implementation note**: the test runs inside a `DB::transaction` with a
final `DB::rollBack()` so the test data doesn't pollute the user's real
history. File uploads use `Storage::fake()` for the evidence step.

## 9. Historical Replay Rebuilding

Three load-bearing rules:

**Rule 1**: Migration writes `realized_pnl` directly from `trades.pnl`.
Do NOT call `replay()` during migration — it would overwrite.

**Rule 2**: Step 5e calls `replay()` once per migrated execution and
asserts the recomputed value matches legacy within 0.01 tolerance.
Discrepancies are real bugs in `ExecutionLifecycleOrchestrator` —
STOP and fix; do not proceed.

**Rule 3**: The `execution.replay_mutated` workflow event is
**suppressed** during migration replay. Migration replay is *structural
reconciliation*, not *behavioral mutation* — firing the event would
spam `workflow_events` with hundreds of no-information audit rows per
user.

Implementation of suppression:
- `ExecutionLifecycleOrchestrator::replay()` accepts an optional
  `MigrationContext $context = null` parameter
- When `$context !== null`, the orchestrator skips the
  `events->record('execution.replay_mutated', ...)` call
- Only the `LegacyTradeReconciler` passes a non-null context; all other
  callers pass null (default), preserving normal behavior

**Analytics consistency**: AN-1 + AN-2 need zero changes. Migrated
executions are first-class `strategy_executions` rows; queries and
insight builders pick them up automatically. The "Legacy Trades"
strategy has only v1, so its `StrategyEvolutionPanel` renders nothing
(consistent with the single-version-strategy invariant from
`INSIGHT_LAYER.md`).

## 10. Rollback Strategy

**Per-user rollback (during cutover)**:
- `migration:rollback --user=N --confirm`
- Uses `legacy_trade_migrations` to find migrated execution IDs
- Deletes each `StrategyExecution` (cascades to legs, evidence, signals, reviews)
- Restores `trade_screenshots` rows from `trade_screenshots_backup`
- Deletes the user's auto-provisioned "Legacy Trades" strategy if it now has zero executions
- Wipes the user's `legacy_trade_migrations` rows
- Idempotent. Tested in CI against fixture data.

**Schema-level rollback (after 5h table drop)**: NOT supported.
Reversing requires a DB-level restore from backup. The 30-day grace
period exists precisely to make this unnecessary.

**Backup tables**: created before any write in step 5c via
`CREATE TABLE trades_backup AS SELECT * FROM trades` (same for
`trade_screenshots`). Persist through the 30-day grace period. Dropped
in 5h.

## 11. Operational Hardening (Phase 5 deliverables)

Three items in scope; rest defer to ROADMAP tech-debt watchlist.

| # | Item | In Phase 5 |
|---|---|---|
| 1 | **Replay row-locking under concurrent edits** | ✅ Phase 5 (migration's replay step exposes any race) |
| 2 | **Migration-replay event suppression** | ✅ Phase 5 (§9) |
| 3 | **Mobile workspace ergonomics audit** | ✅ Phase 5 (brief emphasises real daily trader use) |
| 4 | Form `action_failed` observability for trader | ⬜ Defer |
| 5 | Abandoned-execution recovery view | ⬜ Defer |
| 6 | Multi-leg edit semantics (currently append-only) | ⬜ Defer (decide + document only) |
| 7 | Bulk evidence upload | ⬜ Defer |

Deferred items go into `docs/TODO.md` (the old Tech Debt Watchlist is kept in `docs/archive/ROADMAP.md`).

## 12. Decisions of Record

| # | Decision | Rationale |
|---|---|---|
| 1 | **Auto-provision "Legacy Trades" strategy per user** | Operational continuity over historical categorisation perfection. Trader can re-bucket later. |
| 2 | **One-by-one cutover with manual sign-off** between users | Optimise for confidence and correctness, not throughput. Single-tenant means user count is small. |
| 3 | **Suppress `execution.replay_mutated`** during migration replay | Migration replay is structural reconciliation, not behavioral mutation. Avoid polluting workflow_events. |
| 4 | **30-day grace period** before dropping legacy tables | Cognition-history migration deserves long-tail validation; trader confidence > aggressive cleanup. |
| 5 | **Migrated screenshot category = `setup`** | Avoid one-time `legacy` category polluting evidence taxonomy. |
| 6 | **Direction inference WITH strict anomaly halting** | Corrupted historical semantics would contaminate analytics, cohorts, insights, replay forever. Halt > corrupt. |
| 7 | **Silent redirect post-cutover** | Mapping table answers "where did this go?". Banner is UX residue. |
| 8 | **Persist as `docs/LEGACY_CUTOVER.md`** | Canonical platform-transition architecture; travels via git like other foundation docs. |
| 9 | **Migration-freeze mode** during active windows | Required addition. Prevents split-brain writes during cutover. |
| 10 | **Per-user workflow smoke test** post-migration | Required addition. Schema correctness alone doesn't prove the trader can use the system. |

## 13. Sequencing Table

| Step | Deliverable | Status |
|---|---|---|
| 0 | This document accepted | ✅ this turn |
| 5a-1 | `legacy_trade_migrations` table + `Migration` domain skeleton | ⬜ this turn |
| 5a-2 | `LegacyStrategyProvisioner` + `migration:provision-strategies` CLI | ⬜ this turn |
| 5a-3 | `MigrationPlanCalculator` + `migration:dry-run` CLI | ⬜ this turn |
| 5b | Anomaly resolution gate (operational, not code) | ⬜ pending real data |
| 5c | `LegacyTradeMigrator` + `migration:migrate` CLI + `MigrationFreezeGuard` | ⬜ |
| 5d | `trade_screenshots` → `execution_evidence` repointing | ⬜ |
| 5e | `LegacyTradeReconciler` + `migration:validate` CLI + replay-event suppression | ⬜ |
| 5f | `WorkflowSmokeTest` + `migration:smoke-test` CLI | ⬜ |
| 5g | Legacy code surface removal (separate PRs) | ⬜ |
| 5h | 30-day grace period + final schema cleanup + Migration domain removal | ⬜ |
| OH-1 | Replay row-locking | ⬜ |
| OH-3 | Mobile workspace ergonomics audit | ⬜ |

## 14. Testing Philosophy

Carries over the rings from `ANALYTICS_FOUNDATION.md` §13, with one
addition specific to Phase 5:

- **Determinism via migration**: every existing legacy trade becomes a
  test case for `ExecutionLifecycleOrchestrator`. The validation step
  is essentially a 100% sample test of the replay engine — if any single
  trade's pnl can't be reproduced, we've found a real lifecycle bug.
- **Idempotence**: `provision-strategies`, `migrate`, and `rollback`
  must all be safe to re-run. Each has a regression test asserting
  identical state after second execution.
- **Transactional safety**: migration tests assert that a mid-migration
  exception leaves the database in its pre-migration state (no orphan
  execution rows, no orphan legs, no mapping rows).
- **Freeze-guard chokepoints**: tests assert that with a freeze active,
  every chokepoint method throws `MigrationFrozenException`. With
  freeze released, all methods proceed normally.

## 15. Future Considerations (out of Phase 5)

- AN-3 — charts on stable card contracts
- AN-4 — AI-generated card text
- Phase 6 — Python FastAPI AI engine integration
- Broker API integrations
- Multi-tenant support (currently single-tenant by design)
