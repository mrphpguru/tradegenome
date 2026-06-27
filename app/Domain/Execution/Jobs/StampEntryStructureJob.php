<?php

namespace App\Domain\Execution\Jobs;

use App\Domain\Execution\Actions\StampEntryStructureAction;
use App\Domain\Execution\Models\StrategyExecution;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queued, after-commit trigger for Execution Stamping (MSC Phase 1, build package §1).
 *
 * Dispatched by StrategyExecutionObserver at the entry moment so a stamping miss can
 * never 500 an order entry — the work runs off the request, outside the lifecycle
 * orchestrator. The action it calls is idempotent (captures are immutable) and only
 * writes the entry_* columns, never realized_pnl / realized_r. A failure is swallowed
 * and logged: entry_stamped_at stays null, leaving the row retryable by the
 * structure:stamp-executions command (mirrors the excursion backfill).
 */
final class StampEntryStructureJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly int $executionId)
    {
    }

    public function handle(StampEntryStructureAction $action): void
    {
        $execution = StrategyExecution::find($this->executionId);
        if ($execution === null) {
            return;
        }

        try {
            $action->execute($execution);
        } catch (Throwable $e) {
            Log::warning('Auto entry-structure stamping failed; left retryable', [
                'execution_id' => $this->executionId,
                'error'        => $e->getMessage(),
            ]);
        }
    }
}
