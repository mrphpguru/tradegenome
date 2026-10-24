<?php

namespace App\Domain\Execution\DTOs;

use App\Domain\Execution\Enums\LegKind;
use InvalidArgumentException;

/**
 * A trade recorded after it happened (Log a completed trade): one execution, its entry fill and its exit fills in
 * time order. Exits that do not flatten the position leave the trade open; the last exit of a flat trade closes it
 * (kind Exit, Target or Stop), every earlier one is a partial exit.
 *
 * Times are true UTC instants (the form converts from the trader's timezone); the plan carries time_basis = utc and
 * plan_recorded = after_trade, so planned_at is the entry fill's time and the time the stop was set stays unknown.
 */
final class CompletedTradeData
{
    /** @param list<array{quantity: string, price: string, executedAt: \Carbon\CarbonImmutable, fees: string, kind: LegKind, brokerOrderId: ?string}> $exits */
    public function __construct(
        public readonly ExecutionPlanData $plan,
        public readonly OpenExecutionData $entry,
        public readonly array $exits,
    ) {
        $previous = $entry->executedAt;
        $total = '0';
        foreach ($exits as $i => $exit) {
            if ($exit['executedAt']->lt($previous)) {
                throw new InvalidArgumentException('Exit '.($i + 1).' is before the '.($i === 0 ? 'entry' : 'previous exit').'.');
            }
            if (! in_array($exit['kind'], [LegKind::Exit, LegKind::Target, LegKind::Stop], true)) {
                throw new InvalidArgumentException('Exit '.($i + 1).' must be an exit, target or stop fill.');
            }
            $previous = $exit['executedAt'];
            $total = bcadd($total, $exit['quantity'], 8);
        }
        if (bccomp($total, $entry->quantity, 8) > 0) {
            throw new InvalidArgumentException('The exits close more than the entry opened.');
        }
    }

    public function closesFlat(): bool
    {
        $total = '0';
        foreach ($this->exits as $exit) {
            $total = bcadd($total, $exit['quantity'], 8);
        }

        return $this->exits !== [] && bccomp($total, $this->entry->quantity, 8) === 0;
    }
}
