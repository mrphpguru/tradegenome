<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\DTOs\AddLegData;
use App\Domain\Execution\Metrics\Services\ExecutionMetricsCalculator;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Execution\Repositories\Contracts\TradeLegRepository;
use App\Domain\Execution\StateMachines\ExecutionStateMachine;

/**
 * Adds a mid-execution leg (scale_in or partial_exit) without changing status.
 * Caller is responsible for choosing kind+side that match execution direction.
 */
final class AddLegAction
{
    public function __construct(
        private readonly ExecutionStateMachine $stateMachine,
        private readonly TradeLegRepository $legs,
        private readonly ExecutionMetricsCalculator $metricsCalculator,
    ) {
    }

    public function __invoke(StrategyExecution $execution, AddLegData $data): TradeLeg
    {
        $this->stateMachine->assertCanAddLeg($execution);

        $candidateLegs = $this->legs->forExecution($execution->id)->all();
        $candidateLegs[] = (object) [
            'id' => PHP_INT_MAX,
            'kind' => $data->kind,
            'side' => $data->side,
            'quantity' => $data->quantity,
            'price' => $data->price,
            'fees' => $data->fees,
            'executed_at' => $data->executedAt,
        ];

        $this->metricsCalculator->calculateFromLegs($candidateLegs, $execution->direction);

        return $this->legs->create($execution->id, [
            'kind'            => $data->kind->value,
            'side'            => $data->side->value,
            'quantity'        => $data->quantity,
            'price'           => $data->price,
            'fees'            => $data->fees,
            'executed_at'     => $data->executedAt,
            'broker_order_id' => $data->brokerOrderId,
            'notes'           => $data->notes,
        ]);
    }
}
