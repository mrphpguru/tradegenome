<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;

/**
 * Cancels every child execution that is currently in `planned` status.
 * Open positions are NEVER auto-flattened; the trader must explicitly close
 * or abandon them. Returns count of children cancelled.
 */
final class CancelGroupPlannedExecutionsAction
{
    public function __construct(
        private readonly StrategyExecutionRepository $executions,
    ) {
    }

    public function __invoke(ExecutionGroup $group): int
    {
        $cancelled = 0;
        foreach ($group->executions()->where('status', ExecutionStatus::Planned->value)->get() as $execution) {
            $this->executions->update($execution, [
                'status' => ExecutionStatus::Cancelled->value,
            ]);
            $cancelled++;
        }

        return $cancelled;
    }
}
