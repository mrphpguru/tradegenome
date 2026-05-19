<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use Illuminate\Support\Collection;

/**
 * Mean (closed_at - opened_at) in minutes for closed executions where
 * both timestamps exist.
 */
final class AverageHoldDuration implements ExecutionMetric
{
    public function key(): MetricKey
    {
        return MetricKey::AverageHoldMinutes;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $totalMinutes = 0;
        $count        = 0;

        foreach ($closedExecutions as $execution) {
            if ($execution->opened_at === null || $execution->closed_at === null) {
                continue;
            }
            $totalMinutes += $execution->closed_at->diffInMinutes($execution->opened_at, absolute: true);
            $count++;
        }

        if ($count === 0) {
            return MetricValue::empty('minutes');
        }

        return new MetricValue(
            value:      number_format($totalMinutes / $count, 1, '.', ''),
            sampleSize: $count,
            unit:       'minutes',
        );
    }
}
