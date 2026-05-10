<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;

final class PlanExecutionAction
{
    public function __construct(
        private readonly StrategyExecutionRepository $executions,
    ) {
    }

    public function __invoke(ExecutionPlanData $data): StrategyExecution
    {
        return $this->executions->create($data, ExecutionStatus::Planned);
    }
}
