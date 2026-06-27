# SHIPPED — 2026-06-27 · MSC Phase 1 §1 · Automatic Execution Stamping trigger

The command-only stamping from 2026-06-26 now fires automatically at the entry moment.

**Mechanism** (build package §1: "idempotent enrichment action, queued/after-commit,
outside the orchestrator"): a `StrategyExecutionObserver` dispatches a queued
`StampEntryStructureJob` with `->afterCommit()`.
- `created()` → import path (materializes already-closed/open executions in one go).
- `updated()` gated on `wasChanged('status')` → the plan→open transition (live entry).
- Replay mutates realized_pnl/realized_r, NOT status → `updated()` skips it.
- Set-once: `entry_stamped_at !== null` short-circuits; a null stays retryable via
  `structure:stamp-executions`. The job swallows+logs any throw so a stamping miss can
  never 500 / block a trade.

**Files changed**
- `app/Domain/Execution/Jobs/StampEntryStructureJob.php` (new) — ShouldQueue, holds
  executionId, resolves the action via DI, try/catch + Log::warning.
- `app/Domain/Execution/Observers/StrategyExecutionObserver.php` (new) — the only
  legitimate auto-trigger; created()/updated() with the entry-moment + set-once gates.
- `app/Providers/DomainServiceProvider.php` — `StrategyExecution::observe(...)` in boot().
- `app/Domain/Execution/Actions/StampEntryStructureAction.php` — dropped `final` (see
  deviations) so the job's failure path can be tested with a throwing double.

**Tests added** — `tests/Feature/Domain/Execution/AutoStampEntryStructureTest.php` (11):
open-transition dispatches · import-create dispatches · planned does not · replay-pnl
does not · set-once no-redispatch · job stamps w/ capture · null→command-retries · degraded
skipped · swallows action failure · idempotent on repeat · rolled-back txn stamps nothing.
Full Execution + BrokerImport + MarketData suites green (366, 1830 assertions).

**Architectural decisions**
- Observer over scattered dispatch calls: both write paths go through Eloquent
  (`create`/`fill+save`), so one hook covers open + import + any future path uniformly.
- Job carries the execution id (not the model) and reloads fresh in handle().
- Retry stays the existing `structure:stamp-executions` command (spec-mandated), not queue
  retries — a permanent failure shouldn't loop the worker.

**Deviations from spec** — none material. The action's `final` was removed (behavior
unchanged) purely for testability; the excursion "integration pattern" has no auto-trigger
to copy, so the observer+job plumbing is new (the reused part is the Action's
outside-replay / idempotent / set-once / status-gated shape).

**Follow-up** — Gate-0-gated Structure Events + Salience logging remain the next MSC items
(build plumbing only until capture continuity holds). No UI introduced (req #10).

---

Proceed with Option 1.

Implement the automatic Execution Stamping trigger.

Architecture constraints are non-negotiable.

Requirements:

1. Trigger only after a successful transaction commit.
2. Never run inside the orchestrator replay path.
3. Never block trade execution if stamping fails.
4. Queue or fire-and-forget exactly as specified in the MSC architecture.
5. Preserve idempotency.
6. Preserve replay determinism.
7. Preserve the "set once" behavior of all entry_* fields.
8. Log failures for retry rather than failing the trade.
9. Reuse the existing Execution Excursion integration pattern wherever possible.
10. Do not introduce any UI or user-facing behavior.

Testing requirements:

* Successful automatic stamping
* Transaction rollback does not stamp
* Duplicate trigger remains idempotent
* Missing capture schedules retry
* Degraded capture is skipped correctly
* Replay path never stamps
* Import path behaves correctly
* Existing execution lifecycle tests remain green

Deliverables:

* Files changed
* Tests added
* Architectural decisions made
* Any deviations from the MSC specification
* Remaining follow-up work (if any)

Do not begin Structure Events, Salience, Mirror, or cockpit work.
Keep the implementation strictly limited to automatic execution stamping.
