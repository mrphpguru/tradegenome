<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use Illuminate\Support\Collection;

/**
 * Mean of realized_r (R-multiple) across executions where it's recorded.
 *
 * Executions without realized_r are excluded — typically those without
 * a planned stop, which means R is undefined. Excluding them rather
 * than coercing to 0 keeps the metric honest.
 */
final class AverageR implements ExecutionMetric
{
    public function key(): MetricKey
    {
        return MetricKey::AverageR;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $sum   = '0';
        $count = 0;

        foreach ($closedExecutions as $execution) {
            if ($execution->realized_r === null) {
                continue;
            }
            $sum = bcadd($sum, (string) $execution->realized_r, 4);
            $count++;
        }

        if ($count === 0) {
            return MetricValue::empty('r');
        }

        return new MetricValue(
            value:      bcdiv($sum, (string) $count, 2),
            sampleSize: $count,
            unit:       'r',
        );
    }
}
