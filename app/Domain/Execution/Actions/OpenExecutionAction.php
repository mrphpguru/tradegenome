<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Repositories\Contracts\TradeLegRepository;
use App\Domain\Execution\StateMachines\ExecutionStateMachine;

/**
 * Transitions a planned execution to open by recording the entry leg.
 * Side is derived from the execution's direction; kind is always Entry.
 */
final class OpenExecutionAction
{
    public function __construct(
        private readonly ExecutionStateMachine $stateMachine,
        private readonly StrategyExecutionRepository $executions,
        private readonly TradeLegRepository $legs,
    ) {
    }

    public function __invoke(StrategyExecution $execution, OpenExecutionData $data): StrategyExecution
    {
        $this->stateMachine->assertCanOpen($execution);

        $entrySide = $execution->direction === Direction::Long
            ? LegSide::Buy
            : LegSide::Sell;

        $this->legs->create($execution->id, [
            'kind'            => LegKind::Entry->value,
            'side'            => $entrySide->value,
            'quantity'        => $data->quantity,
            'price'           => $data->price,
            'fees'            => $data->fees,
            'executed_at'     => $data->executedAt,
            'broker_order_id' => $data->brokerOrderId,
            'notes'           => $data->notes,
        ]);

        return $this->executions->update($execution, [
            'status'    => ExecutionStatus::Open->value,
            'opened_at' => $data->executedAt,
        ]);
    }
}
