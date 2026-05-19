<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use App\Domain\Analytics\Support\Percentile;
use Illuminate\Support\Collection;

/**
 * Median minutes between opened_at and closed_at across closed
 * executions where both timestamps exist.
 *
 * Median is preferred over mean for hold-duration baselines because
 * one long-held outlier can drag the mean wildly while the median
 * stays representative of typical behavior.
 */
final class MedianHoldDuration implements ExecutionMetric
{
    public function key(): MetricKey
    {
        return MetricKey::MedianHoldMinutes;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $minutes = [];

        foreach ($closedExecutions as $execution) {
            if ($execution->opened_at === null || $execution->closed_at === null) {
                continue;
            }
            $minutes[] = $execution->closed_at->diffInMinutes($execution->opened_at, absolute: true);
        }

        if ($minutes === []) {
            return MetricValue::empty('minutes');
        }

        $median = Percentile::median($minutes);

        return new MetricValue(
            value:      number_format($median ?? 0, 1, '.', ''),
            sampleSize: count($minutes),
            unit:       'minutes',
        );
    }
}
