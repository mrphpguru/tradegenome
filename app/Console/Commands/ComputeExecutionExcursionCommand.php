<?php

namespace App\Console\Commands;

use App\Domain\Execution\Actions\ComputeExecutionExcursionAction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use Illuminate\Console\Command;
use Throwable;

/**
 * MFE/MAE enrichment runner (Market Data Consumer #1). Computes excursion for one
 * closed execution or every closed-but-unenriched one. Read-only w.r.t. realized
 * P&L; safe to re-run (idempotent). Live results require a real candle provider
 * (KN-2) — until then the default Fake provider yields no data and rows stay null.
 */
class ComputeExecutionExcursionCommand extends Command
{
    protected $signature = 'executions:compute-excursion
        {execution? : A single strategy_execution id (defaults to all closed, unenriched)}
        {--force : Recompute even if excursion was already computed}';

    protected $description = 'Compute MFE/MAE for closed executions from market-data candles.';

    public function handle(ComputeExecutionExcursionAction $action): int
    {
        $query = StrategyExecution::query()->where('status', ExecutionStatus::Closed->value);

        if ($id = $this->argument('execution')) {
            $query->whereKey($id);
        } elseif (! $this->option('force')) {
            $query->whereNull('excursion_computed_at');
        }

        $executions = $query->get();

        if ($executions->isEmpty()) {
            $this->info('No matching closed executions.');

            return self::SUCCESS;
        }

        $computed = 0;
        $skipped = 0;

        foreach ($executions as $execution) {
            try {
                $result = $action->execute($execution);
            } catch (Throwable $e) {
                $this->warn("Execution #{$execution->id}: failed — {$e->getMessage()}");
                $skipped++;

                continue;
            }

            if ($result === null) {
                $skipped++;

                continue;
            }

            $computed++;
            $this->line("Execution #{$execution->id}: MFE {$result->mfePoints} / MAE {$result->maePoints}"
                .($result->mfeR !== null ? " (MFE {$result->mfeR}R / MAE {$result->maeR}R)" : ''));
        }

        $this->info("Computed {$computed}, skipped {$skipped} (no data / ineligible).");

        return self::SUCCESS;
    }
}
