<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use Illuminate\Support\Collection;

/**
 * Count of executions in the input. Trivially trivial but lives in
 * the metric pipeline so cohort reports can list sample sizes
 * uniformly alongside other metrics.
 */
final class TradeCount implements ExecutionMetric
{
    public function key(): MetricKey
    {
        return MetricKey::TradeCount;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $n = $closedExecutions->count();

        return new MetricValue(
            value:      (string) $n,
            sampleSize: $n,
            unit:       'count',
        );
    }
}
