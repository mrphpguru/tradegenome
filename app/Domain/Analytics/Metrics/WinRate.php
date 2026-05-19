<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use Illuminate\Support\Collection;

/**
 * Win rate = wins / (wins + losses).
 *
 * Breakeven trades (realized_pnl == 0) are excluded from BOTH numerator
 * and denominator — they're neither wins nor losses, so they don't
 * belong in either bucket. The sampleSize reported on MetricValue is
 * therefore (wins + losses), not the input count.
 *
 * Returned as a decimal string in [0, 1] with unit='pct'. Renderers
 * format as percentage.
 */
final class WinRate implements ExecutionMetric
{
    public function key(): MetricKey
    {
        return MetricKey::WinRate;
    }

    public function calculate(Collection $closedExecutions): MetricValue
    {
        $wins   = 0;
        $losses = 0;

        foreach ($closedExecutions as $execution) {
            $pnl = (string) ($execution->realized_pnl ?? '0');
            $cmp = bccomp($pnl, '0', 8);
            if ($cmp > 0) {
                $wins++;
            } elseif ($cmp < 0) {
                $losses++;
            }
        }

        $decided = $wins + $losses;
        if ($decided === 0) {
            return MetricValue::empty('pct');
        }

        $ratio = bcdiv((string) $wins, (string) $decided, 4);

        return new MetricValue(
            value:      $ratio,
            sampleSize: $decided,
            unit:       'pct',
        );
    }
}
