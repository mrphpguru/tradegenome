<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\Support\Percentile;
use Illuminate\Support\Collection;

/**
 * Five-number summary of realized_r distribution.
 *
 * Separate from the single-value metrics because cohort comparisons
 * collapse to scalar deltas; distributions are reported on their own,
 * typically alongside a histogram in the UI later.
 *
 * Returns null fields on empty input.
 */
final class RDistribution
{
    /**
     * @param  Collection<int, \App\Domain\Execution\Models\StrategyExecution>  $closedExecutions
     * @return array{
     *     count: int,
     *     min:   ?float,
     *     p25:   ?float,
     *     median:?float,
     *     p75:   ?float,
     *     max:   ?float,
     *     mean:  ?float,
     * }
     */
    public function calculate(Collection $closedExecutions): array
    {
        $rs = $closedExecutions
            ->filter(fn ($e) => $e->realized_r !== null)
            ->map(fn ($e) => (float) $e->realized_r)
            ->values()
            ->all();

        $count = count($rs);

        if ($count === 0) {
            return [
                'count'  => 0,
                'min'    => null,
                'p25'    => null,
                'median' => null,
                'p75'    => null,
                'max'    => null,
                'mean'   => null,
            ];
        }

        $sorted = $rs;
        sort($sorted);

        return [
            'count'  => $count,
            'min'    => $sorted[0],
            'p25'    => Percentile::compute($rs, 0.25),
            'median' => Percentile::median($rs),
            'p75'    => Percentile::compute($rs, 0.75),
            'max'    => $sorted[$count - 1],
            'mean'   => array_sum($rs) / $count,
        ];
    }
}
