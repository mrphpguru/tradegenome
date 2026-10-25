<?php

namespace App\Domain\Execution\StateMachines;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Exceptions\InvalidExecutionStateTransition;
use App\Domain\Execution\Models\StrategyExecution;

/**
 * Authoritative gate for status transitions on StrategyExecution.
 * Every action that mutates status must consult this class first.
 *
 *   planned ──open()──→ open ──addLeg()──→ open
 *      │                  │                   │
 *      ↓                  ├──close()──→ closed
 *   cancelled              │
 *                         └──abandon()──→ abandoned
 *
 *   open / closed / abandoned ──void()──→ voided   (recorded, but did not happen as recorded; kept with a reason)
 */
final class ExecutionStateMachine
{
    public function assertCanOpen(StrategyExecution $execution): void
    {
        $this->require($execution, ExecutionStatus::Planned, 'open');
    }

    public function assertCanAddLeg(StrategyExecution $execution): void
    {
        $this->require($execution, ExecutionStatus::Open, 'add a leg to');
    }

    public function assertCanClose(StrategyExecution $execution): void
    {
        $this->require($execution, ExecutionStatus::Open, 'close');
    }

    public function assertCanCancel(StrategyExecution $execution): void
    {
        $this->require($execution, ExecutionStatus::Planned, 'cancel');
    }

    public function assertCanAbandon(StrategyExecution $execution): void
    {
        $this->require($execution, ExecutionStatus::Open, 'abandon');
    }

    public function assertCanVoid(StrategyExecution $execution): void
    {
        if (! in_array($execution->status, [ExecutionStatus::Open, ExecutionStatus::Closed, ExecutionStatus::Abandoned], true)) {
            throw InvalidExecutionStateTransition::cannot('void', $execution->status, ExecutionStatus::Closed);
        }
    }

    private function require(StrategyExecution $execution, ExecutionStatus $required, string $verb): void
    {
        if ($execution->status !== $required) {
            throw InvalidExecutionStateTransition::cannot($verb, $execution->status, $required);
        }
    }
}
