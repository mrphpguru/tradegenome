<?php

namespace App\Console\Commands;

use App\Domain\Execution\Actions\StampEntryStructureAction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use Illuminate\Console\Command;
use Throwable;

/**
 * Execution Stamping runner (MSC Phase 1). Stamps the entry-moment market structure onto one
 * execution or every open/closed-but-unstamped one. Read-only w.r.t. realized P&L; safe to
 * re-run (idempotent, captures are immutable). Rows with no capture near entry stay null and
 * are retried on the next run — this stamp is non-backfillable for pre-warehouse trades.
 */
class StampEntryStructureCommand extends Command
{
    protected $signature = 'structure:stamp-executions
        {execution? : A single strategy_execution id (defaults to all open/closed, unstamped)}
        {--force : Re-stamp even if entry structure was already stamped (e.g. after a registry version bump)}';

    protected $description = 'Stamp the entry-moment market structure (archetype + levels) onto executions.';

    public function handle(StampEntryStructureAction $action): int
    {
        $query = StrategyExecution::query()
            ->whereIn('status', [ExecutionStatus::Open->value, ExecutionStatus::Closed->value]);

        if ($id = $this->argument('execution')) {
            $query->whereKey($id);
        } elseif (! $this->option('force')) {
            $query->whereNull('entry_stamped_at');
        }

        $executions = $query->get();

        if ($executions->isEmpty()) {
            $this->info('No matching open/closed executions.');

            return self::SUCCESS;
        }

        $stamped = 0;
        $skipped = 0;

        foreach ($executions as $execution) {
            try {
                $stamp = $action->execute($execution);
            } catch (Throwable $e) {
                $this->warn("Execution #{$execution->id}: failed — {$e->getMessage()}");
                $skipped++;

                continue;
            }

            if ($stamp === null) {
                $skipped++;

                continue;
            }

            $stamped++;
            $this->line("Execution #{$execution->id}: {$stamp->archetype} "
                ."(support {$stamp->support} / resistance {$stamp->resistance}, dte {$stamp->dte}, capture #{$stamp->captureId})");
        }

        $this->info("Stamped {$stamped}, skipped {$skipped} (no capture near entry / ineligible).");

        return self::SUCCESS;
    }
}
