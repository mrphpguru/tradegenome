<?php

namespace App\Domain\Execution\Metrics\Services;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Metrics\DTOs\ExecutionMetrics;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonInterface;

final class ExecutionMetricsCalculator
{
    public const SCALE = 8;

    public function __construct(
        private readonly LegMatchingEngine $matchingEngine = new LegMatchingEngine(),
    ) {
    }

    public function calculate(StrategyExecution $execution): ExecutionMetrics
    {
        return $this->calculateFromLegs(
            legs: $execution->legs()->get(),
            direction: $execution->direction,
        );
    }

    public function calculateFromLegs(iterable $legs, Direction $direction): ExecutionMetrics
    {
        $orderedLegs = $this->orderedLegs($legs);
        $matching = $this->matchingEngine->match($orderedLegs, $direction);

        $grossPnl = '0';
        $winningLegsCount = 0;
        $losingLegsCount = 0;

        foreach ($matching['realizations'] as $realization) {
            $grossPnl = bcadd($grossPnl, $realization->grossPnl, self::SCALE);

            $comparison = bccomp($realization->grossPnl, '0', self::SCALE);
            if ($comparison > 0) {
                $winningLegsCount++;
            } elseif ($comparison < 0) {
                $losingLegsCount++;
            }
        }

        $totalFees = $this->totalFees($orderedLegs);

        return new ExecutionMetrics(
            grossPnl: $grossPnl,
            netPnl: bcsub($grossPnl, $totalFees, self::SCALE),
            totalFees: $totalFees,
            totalQuantity: $matching['total_quantity'],
            openQuantity: $matching['open_quantity'],
            closedQuantity: $matching['closed_quantity'],
            winningLegsCount: $winningLegsCount,
            losingLegsCount: $losingLegsCount,
            executionDurationMinutes: $this->durationMinutes($orderedLegs),
            legRealizations: $matching['realizations'],
        );
    }

    /**
     * @return list<object>
     */
    private function orderedLegs(iterable $legs): array
    {
        $ordered = is_array($legs) ? array_values($legs) : array_values(iterator_to_array($legs));

        usort($ordered, function (object $left, object $right): int {
            $leftTime = $this->timestamp($left->executed_at ?? null);
            $rightTime = $this->timestamp($right->executed_at ?? null);

            if ($leftTime !== $rightTime) {
                return $leftTime <=> $rightTime;
            }

            return ((int) ($left->id ?? 0)) <=> ((int) ($right->id ?? 0));
        });

        return $ordered;
    }

    /**
     * @param list<object> $legs
     */
    private function totalFees(array $legs): string
    {
        $total = '0';

        foreach ($legs as $leg) {
            if ($leg->fees === null) {
                continue;
            }

            $total = bcadd($total, (string) $leg->fees, self::SCALE);
        }

        return $total;
    }

    /**
     * @param list<object> $legs
     */
    private function durationMinutes(array $legs): ?int
    {
        if ($legs === []) {
            return null;
        }

        $first = $legs[0]->executed_at ?? null;
        $last = $legs[array_key_last($legs)]->executed_at ?? null;

        if (! $first instanceof CarbonInterface || ! $last instanceof CarbonInterface) {
            return null;
        }

        return (int) $first->diffInMinutes($last);
    }

    private function timestamp(mixed $value): int
    {
        return $value instanceof CarbonInterface ? $value->getTimestamp() : 0;
    }
}
