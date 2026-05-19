<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use App\Domain\Execution\Enums\LegKind;
use Illuminate\Support\Collection;

/**
 * Average number of legs of a given kind per execution.
 *
 * Example: with $kind = LegKind::ScaleIn, a trader who scaled into 4 of
 * 10 executions (twice in two of them, once in the others) gets a
 * frequency of 6 / 10 = 0.6.
 *
 * Executions MUST have their `legs` relation pre-loaded — this metric
 * is pure and never touches the DB. Queries are responsible for the
 * eager load.
 */
final class LegKindFrequency implements ExecutionMetric
{
    public function __construct(
        private readonly LegKind $kind,
        private readonly MetricKey $metricKey,
    ) {
    }

    public function key(): MetricKey
    {
        return $this->metricKey;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $totalCount   = 0;
        $executionN   = $closedExecutions->count();

        if ($executionN === 0) {
            return MetricValue::empty('count');
        }

        foreach ($closedExecutions as $execution) {
            $totalCount += $execution->legs->filter(
                fn ($leg) => $leg->kind === $this->kind,
            )->count();
        }

        return new MetricValue(
            value:      number_format($totalCount / $executionN, 2, '.', ''),
            sampleSize: $executionN,
            unit:       'count',
        );
    }
}
