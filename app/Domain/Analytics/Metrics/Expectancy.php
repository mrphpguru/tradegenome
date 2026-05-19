<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use Illuminate\Support\Collection;

/**
 * Expectancy = arithmetic mean of realized_pnl across all closed
 * executions in the input.
 *
 * Trades with NULL realized_pnl are excluded (defensive — well-formed
 * closed executions should always have it). Currency is whatever the
 * underlying executions use — analytics doesn't try to normalize.
 */
final class Expectancy implements ExecutionMetric
{
    public function key(): MetricKey
    {
        return MetricKey::Expectancy;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $sum   = '0';
        $count = 0;

        foreach ($closedExecutions as $execution) {
            if ($execution->realized_pnl === null) {
                continue;
            }
            $sum = bcadd($sum, (string) $execution->realized_pnl, 8);
            $count++;
        }

        if ($count === 0) {
            return MetricValue::empty('inr');
        }

        return new MetricValue(
            value:      bcdiv($sum, (string) $count, 2),
            sampleSize: $count,
            unit:       'inr',
        );
    }
}
