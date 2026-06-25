<?php

namespace App\Domain\MarketData\Services;

/**
 * Resolves the structural band half-width `b` around spot for one capture — the §7 hybrid
 * rule from docs/MK-1_PRIMITIVE_LAYER_V2.md: moneyness target (primary), widened by a
 * strike-count FLOOR so sparse commodity grids still hold a wall per side, then a moneyness
 * CAP so a thin chain can't dilute back to full-chain (the v1 bug). Pure; no I/O.
 *
 * Band params are per-instrument config (`marketdata.primitives.band_config`), versioned by
 * band_config_version — uncalibrated starting guesses until the 5-day sweep.
 */
final class BandResolver
{
    /**
     * @param  list<float>  $strikes  every strike price present in the capture (any order)
     * @param  array{m: float, m_max: float, min_side: int}  $params
     * @return array{b: float, low: float, high: float, callStrikes: int, putStrikes: int, reason: string}
     */
    public function resolve(array $strikes, float $spot, array $params): array
    {
        $m = $params['m'];
        $mMax = $params['m_max'];
        $minSide = max(1, $params['min_side']);

        $above = array_values(array_filter($strikes, fn ($k) => $k >= $spot));
        $below = array_values(array_filter($strikes, fn ($k) => $k <= $spot));
        sort($above);                          // ascending: closest above first
        rsort($below);                         // descending: closest below first

        $bTarget = $m * $spot;
        $cap = $mMax * $spot;

        // Half-width needed to admit min_side strikes on a side; INF if the side can't reach it.
        $needCall = count($above) >= $minSide ? $above[$minSide - 1] - $spot : INF;
        $needPut = count($below) >= $minSide ? $spot - $below[$minSide - 1] : INF;
        $needFloor = max($needCall, $needPut);

        $capped = false;
        if (is_infinite($needFloor)) {
            // A side cannot reach the floor even with every strike — widen to the cap and accept it.
            $b = $cap;
            $capped = true;
        } else {
            $b = max($bTarget, $needFloor);
            if ($b > $cap) {
                $b = $cap;
                $capped = true;
            }
        }

        $reason = match (true) {
            $capped => 'cap',
            $b > $bTarget => 'floor',
            default => 'target',
        };

        $low = $spot - $b;
        $high = $spot + $b;

        return [
            'b' => $b,
            'low' => $low,
            'high' => $high,
            'callStrikes' => count(array_filter($strikes, fn ($k) => $k >= $spot && $k <= $high)),
            'putStrikes' => count(array_filter($strikes, fn ($k) => $k <= $spot && $k >= $low)),
            'reason' => $reason,
        ];
    }
}
