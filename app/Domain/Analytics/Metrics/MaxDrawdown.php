<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use Illuminate\Support\Collection;

/**
 * Peak-to-trough decline in cumulative realized_pnl, ordered by closed_at.
 *
 * The returned value is the *magnitude* of the worst drawdown (always
 * non-negative). For a trader who never had a losing streak, returns
 * '0.00'. Executions without realized_pnl or closed_at are skipped.
 */
final class MaxDrawdown implements ExecutionMetric
{
    public function key(): MetricKey
    {
        return MetricKey::MaxDrawdown;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $ordered = $closedExecutions
            ->filter(fn ($e) => $e->realized_pnl !== null && $e->closed_at !== null)
            ->sortBy(fn ($e) => $e->closed_at->getTimestamp())
            ->values();

        if ($ordered->isEmpty()) {
            return MetricValue::empty('inr');
        }

        $cumulative = '0';
        $peak       = '0';
        $worstDD    = '0';

        foreach ($ordered as $execution) {
            $cumulative = bcadd($cumulative, (string) $execution->realized_pnl, 8);

            if (bccomp($cumulative, $peak, 8) > 0) {
                $peak = $cumulative;
            }

            $drawdown = bcsub($peak, $cumulative, 8);
            if (bccomp($drawdown, $worstDD, 8) > 0) {
                $worstDD = $drawdown;
            }
        }

        return new MetricValue(
            value:      bcadd($worstDD, '0', 2), // canonicalize to 2 dp
            sampleSize: $ordered->count(),
            unit:       'inr',
        );
    }
}
