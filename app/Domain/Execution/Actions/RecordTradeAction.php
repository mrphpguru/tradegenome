<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Models\StrategyExecution;

/**
 * "Log a trade" — the trader-facing primitive.
 *
 * Plans the execution and opens it in one atomic action. The architectural
 * planned→open distinction is preserved (used by power-users who want
 * to record the plan before the fill), but the simple/common case is
 * one click: trade goes from idea to open in a single transaction.
 */
final class RecordTradeAction
{
    public function __construct(
        private readonly PlanExecutionAction $plan,
        private readonly OpenExecutionAction $open,
    ) {
    }

    public function __invoke(ExecutionPlanData $planData, OpenExecutionData $openData): StrategyExecution
    {
        $execution = ($this->plan)($planData);

        return ($this->open)($execution, $openData);
    }
}
