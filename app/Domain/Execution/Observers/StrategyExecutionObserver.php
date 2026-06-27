<?php

namespace App\Domain\Execution\Observers;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Jobs\StampEntryStructureJob;
use App\Domain\Execution\Models\StrategyExecution;

/**
 * Auto-triggers Execution Stamping at the entry moment (MSC Phase 1, build package §1).
 *
 * The only legitimate trigger for automatic stamping. Dispatches a queued, after-commit
 * job — it NEVER stamps inline and NEVER runs inside ExecutionLifecycleOrchestrator's
 * deterministic replay (replay mutates realized_pnl/realized_r, not status, so updated()
 * skips it). Fires for:
 *   - created(): the import path materializes already-closed (or open) executions in one go.
 *   - updated(): the plan→open transition (the live entry moment).
 *
 * Set-once: once entry_stamped_at is set, no further dispatch. A null stamp stays retryable
 * via the structure:stamp-executions command — the trade is never blocked by a stamping miss.
 */
final class StrategyExecutionObserver
{
    public function created(StrategyExecution $execution): void
    {
        $this->dispatchIfEntryMoment($execution);
    }

    public function updated(StrategyExecution $execution): void
    {
        // Entry transition only — not the pnl/realized_r mutations replay performs.
        if (! $execution->wasChanged('status')) {
            return;
        }

        $this->dispatchIfEntryMoment($execution);
    }

    private function dispatchIfEntryMoment(StrategyExecution $execution): void
    {
        if ($execution->entry_stamped_at !== null) {
            return; // already stamped — set once
        }

        if (! in_array($execution->status, [ExecutionStatus::Open, ExecutionStatus::Closed], true)) {
            return; // planned/cancelled — no entry has happened yet
        }

        StampEntryStructureJob::dispatch($execution->id)->afterCommit();
    }
}
