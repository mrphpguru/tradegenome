<?php

namespace App\Domain\Analytics\Support;

/**
 * Pure percentile computation with linear interpolation between adjacent
 * ranks (the "type 7" method, matching Excel/numpy default).
 *
 * Returns null when the input is empty so callers can distinguish
 * "no data" from a real value of 0.
 */
final class Percentile
{
    /**
     * @param  array<int|string, int|float|string>  $values
     * @param  float  $p  percentile in [0, 1]
     */
    public static function compute(array $values, float $p): ?float
    {
        if ($values === []) {
            return null;
        }

        if ($p < 0 || $p > 1) {
            throw new \InvalidArgumentException('Percentile p must be in [0, 1].');
        }

        $floats = array_values(array_map(static fn ($v): float => (float) $v, $values));
        sort($floats);

        $n = count($floats);
        if ($n === 1) {
            return $floats[0];
        }

        $rank      = $p * ($n - 1);
        $lowerIdx  = (int) floor($rank);
        $upperIdx  = (int) ceil($rank);
        $fraction  = $rank - $lowerIdx;

        if ($lowerIdx === $upperIdx) {
            return $floats[$lowerIdx];
        }

        return $floats[$lowerIdx] + $fraction * ($floats[$upperIdx] - $floats[$lowerIdx]);
    }

    /**
     * Convenience: median (p50) — null when empty.
     *
     * @param  array<int|string, int|float|string>  $values
     */
    public static function median(array $values): ?float
    {
        return self::compute($values, 0.5);
    }
}
