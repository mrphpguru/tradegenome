<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\StateMachines\ExecutionStateMachine;

final class AbandonExecutionAction
{
    public function __construct(
        private readonly ExecutionStateMachine $stateMachine,
        private readonly StrategyExecutionRepository $executions,
    ) {
    }

    public function __invoke(StrategyExecution $execution): StrategyExecution
    {
        $this->stateMachine->assertCanAbandon($execution);

        return $this->executions->update($execution, [
            'status' => ExecutionStatus::Abandoned->value,
        ]);
    }
}
