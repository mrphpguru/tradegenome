<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\StateMachines\ExecutionStateMachine;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class VoidExecutionAction
{
    public function __construct(
        private readonly ExecutionStateMachine $stateMachine,
        private readonly StrategyExecutionRepository $executions,
    ) {
    }

    public function __invoke(StrategyExecution $execution, string $reason): StrategyExecution
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A void needs a reason.');
        }
        $this->stateMachine->assertCanVoid($execution);

        return $this->executions->update($execution, [
            'status'      => ExecutionStatus::Voided->value,
            'voided_at'   => CarbonImmutable::now('UTC'),
            'void_reason' => mb_substr(trim($reason), 0, 255),
        ]);
    }
}
