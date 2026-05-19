<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use Illuminate\Support\Collection;

/**
 * Fraction of executions that belong to a multi-execution group within
 * the input collection — i.e. trades the trader hedged or paired with
 * a sibling decision.
 *
 * Important semantic: hedged-ness is judged WITHIN the result set, not
 * against the full history. An execution in a group whose other members
 * fall outside the analysis period will NOT show as hedged. This keeps
 * the metric reproducible from the input alone (no extra DB) and is
 * consistent with the derive-on-read principle.
 *
 * Returned value is a decimal string in [0, 1] with unit='pct'.
 */
final class HedgeUsageFrequency implements ExecutionMetric
{
    public function key(): MetricKey
    {
        return MetricKey::HedgeUsageFrequency;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $total = $closedExecutions->count();
        if ($total === 0) {
            return MetricValue::empty('pct');
        }

        $groupCounts = $closedExecutions
            ->filter(fn ($e) => $e->execution_group_id !== null)
            ->groupBy('execution_group_id')
            ->map(fn ($g) => $g->count());

        $hedged = $closedExecutions->filter(function ($e) use ($groupCounts): bool {
            return $e->execution_group_id !== null
                && ($groupCounts[$e->execution_group_id] ?? 0) > 1;
        })->count();

        return new MetricValue(
            value:      bcdiv((string) $hedged, (string) $total, 4),
            sampleSize: $total,
            unit:       'pct',
        );
    }
}
