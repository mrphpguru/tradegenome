<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\DTOs\CloseExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Metrics\Services\ExecutionMetricsCalculator;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Repositories\Contracts\TradeLegRepository;
use App\Domain\Execution\StateMachines\ExecutionStateMachine;
use App\Domain\Execution\Support\PnlCalculator;
use App\Domain\Execution\Support\PositionMath;

/**
 * Records the closing leg, computes realized P&L from ALL legs (including the
 * just-recorded close), persists realized_pnl + realized_r, transitions status.
 *
 * Side is derived from execution direction (long → Sell to flatten, short → Buy).
 * Quantity defaults to whatever open quantity remains after prior legs.
 */
final class CloseExecutionAction
{
    public function __construct(
        private readonly ExecutionStateMachine $stateMachine,
        private readonly StrategyExecutionRepository $executions,
        private readonly TradeLegRepository $legs,
        private readonly ExecutionMetricsCalculator $metricsCalculator,
    ) {
    }

    public function __invoke(StrategyExecution $execution, CloseExecutionData $data): StrategyExecution
    {
        $this->stateMachine->assertCanClose($execution);

        $closingSide = $execution->direction === Direction::Long
            ? LegSide::Sell
            : LegSide::Buy;

        $existingLegs = $this->legs->forExecution($execution->id);
        $closingQty   = $data->quantity ?? PositionMath::openQuantity($existingLegs);

        $candidateLegs = $existingLegs->all();
        $candidateLegs[] = (object) [
            'id' => PHP_INT_MAX,
            'kind' => $data->kind,
            'side' => $closingSide,
            'quantity' => $closingQty,
            'price' => $data->price,
            'fees' => $data->fees,
            'executed_at' => $data->executedAt,
        ];
        $metrics = $this->metricsCalculator->calculateFromLegs($candidateLegs, $execution->direction);

        $this->legs->create($execution->id, [
            'kind'            => $data->kind->value,
            'side'            => $closingSide->value,
            'quantity'        => $closingQty,
            'price'           => $data->price,
            'fees'            => $data->fees,
            'executed_at'     => $data->executedAt,
            'broker_order_id' => $data->brokerOrderId,
            'notes'           => $data->notes,
        ]);

        $realizedPnl = $metrics->netPnl;
        $realizedR   = PnlCalculator::rMultiple(
            plannedQuantity: $execution->planned_quantity !== null ? (string) $execution->planned_quantity : null,
            plannedEntry:    $execution->planned_entry    !== null ? (string) $execution->planned_entry    : null,
            plannedStop:     $execution->planned_stop     !== null ? (string) $execution->planned_stop     : null,
            realizedPnl:     $realizedPnl,
        );

        return $this->executions->update($execution, [
            'status'       => ExecutionStatus::Closed->value,
            'closed_at'    => $data->executedAt,
            'realized_pnl' => $realizedPnl,
            'realized_r'   => $realizedR,
        ]);
    }
}
