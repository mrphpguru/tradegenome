<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use App\Domain\Analytics\Support\Percentile;
use Illuminate\Support\Collection;

/**
 * Median realized_r — more robust than mean against outlier home-runs
 * or rare large losers that skew the average.
 */
final class MedianR implements ExecutionMetric
{
    public function key(): MetricKey
    {
        return MetricKey::MedianR;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $rs = $closedExecutions
            ->filter(fn ($e) => $e->realized_r !== null)
            ->map(fn ($e) => (float) $e->realized_r)
            ->values()
            ->all();

        if ($rs === []) {
            return MetricValue::empty('r');
        }

        $median = Percentile::median($rs);

        return new MetricValue(
            value:      number_format($median ?? 0, 2, '.', ''),
            sampleSize: count($rs),
            unit:       'r',
        );
    }
}
