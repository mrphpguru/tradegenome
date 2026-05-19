<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use Illuminate\Support\Collection;

/**
 * Mean of `discipline_score` (1..5) from each execution's CURRENT review
 * version. Unreviewed executions and executions with a null discipline
 * score are excluded — coercing them to 0 or omitting either side would
 * silently bias the average.
 *
 * Reports the count of contributing executions on `sampleSize`, not the
 * full input size. A 50-execution period with only 3 reviewed executions
 * yields sampleSize=3.
 */
final class AverageDisciplineScore implements ExecutionMetric
{
    public function key(): MetricKey
    {
        return MetricKey::AverageDisciplineScore;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $sum   = 0;
        $count = 0;

        foreach ($closedExecutions as $execution) {
            $score = $execution->executionReview?->currentVersion?->discipline_score;
            if ($score === null) {
                continue;
            }
            $sum   += (int) $score;
            $count++;
        }

        if ($count === 0) {
            return MetricValue::empty('score');
        }

        return new MetricValue(
            value:      number_format($sum / $count, 2, '.', ''),
            sampleSize: $count,
            unit:       'score',
        );
    }
}
