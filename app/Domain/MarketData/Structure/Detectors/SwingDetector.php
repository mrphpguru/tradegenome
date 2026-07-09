<?php

namespace App\Domain\MarketData\Structure\Detectors;

use App\Domain\MarketData\Structure\DTOs\Swing;
use App\Domain\MarketData\Structure\Enums\SwingKind;
use App\Domain\MarketData\Structure\Enums\SwingScope;

/**
 * Layer 1 of the classic candle-SMC Structure engine (docs/smc-engine-clasic/00_ARCHITECTURE.md §3).
 * Detects swing pivots on one instrument · one timeframe as strict fractals: a bar is a swing high
 * if its high is strictly greater than the highs of the `k` bars on each side (mirror for lows).
 * Strictness excludes plateaus, so a run of equal highs yields no pivot.
 *
 * Two strengths give two tiers: a pivot that clears the **external** strength is an External (major
 * structure) swing; one that clears only the **internal** strength is Internal. A pivot is
 * classified once, by the highest strength it satisfies in the given series — deterministic and
 * non-repainting for a fixed series.
 *
 * No look-ahead: a strength-`k` pivot needs `k` confirming bars to its right, so pivots within `k`
 * bars of the series end are never emitted, and each Swing records `confirmedAtIndex = i + k` — the
 * bar at which it first became knowable. A backtest as-of bar T reads only pivots with
 * `confirmedAtIndex <= T`.
 *
 * Pure: no candles are loaded here and nothing is written. The same bars + strengths always yield
 * the same swings.
 */
final class SwingDetector
{
    /**
     * @param  iterable<array-key, mixed>  $bars  ordered oldest→newest; each item exposes `high`,
     *                                            `low` and (optional) `ts` via array key or property
     * @return Swing[]  ordered by bar index (a bar may yield both a high and a low pivot)
     */
    public function detect(iterable $bars, int $internalStrength = 2, int $externalStrength = 5): array
    {
        $internal = max(1, $internalStrength);
        $external = max($internal, $externalStrength);

        $rows = $this->normalize($bars);
        $highs = array_column($rows, 'high');
        $lows = array_column($rows, 'low');
        $n = count($rows);

        $swings = [];
        for ($i = 0; $i < $n; $i++) {
            if (($scope = $this->scopeAt($highs, $i, true, $internal, $external)) !== null) {
                [$sc, $k] = $scope;
                $swings[] = new Swing($i, $rows[$i]['ts'], (float) $highs[$i], SwingKind::High, $sc, $k, $i + $k);
            }
            if (($scope = $this->scopeAt($lows, $i, false, $internal, $external)) !== null) {
                [$sc, $k] = $scope;
                $swings[] = new Swing($i, $rows[$i]['ts'], (float) $lows[$i], SwingKind::Low, $sc, $k, $i + $k);
            }
        }

        return $swings;
    }

    /**
     * The strongest scope a pivot at $i satisfies, or null if it is not even an internal pivot.
     *
     * @param  list<float>  $values
     * @return array{0: SwingScope, 1: int}|null  [scope, strength]
     */
    private function scopeAt(array $values, int $i, bool $high, int $internal, int $external): ?array
    {
        if ($this->isStrictPivot($values, $i, $external, $high)) {
            return [SwingScope::External, $external];
        }
        if ($this->isStrictPivot($values, $i, $internal, $high)) {
            return [SwingScope::Internal, $internal];
        }

        return null;
    }

    /**
     * Strict fractal test: $values[$i] is strictly beyond every one of the $k neighbours on each
     * side. Returns false at the edges (fewer than $k bars on a side) — that is the no-look-ahead
     * guard for the right edge.
     *
     * @param  list<float>  $values
     */
    private function isStrictPivot(array $values, int $i, int $k, bool $high): bool
    {
        $n = count($values);
        if ($i - $k < 0 || $i + $k > $n - 1) {
            return false;
        }

        $pivot = $values[$i];
        for ($j = $i - $k; $j <= $i + $k; $j++) {
            if ($j === $i) {
                continue;
            }
            if ($high ? $values[$j] >= $pivot : $values[$j] <= $pivot) {
                return false;
            }
        }

        return true;
    }

    /**
     * Normalize arbitrary bar rows (arrays or objects — e.g. MarketCandle) into a compact list.
     *
     * @param  iterable<array-key, mixed>  $bars
     * @return list<array{ts: ?string, high: float, low: float}>
     */
    private function normalize(iterable $bars): array
    {
        $rows = [];
        foreach ($bars as $bar) {
            $ts = data_get($bar, 'ts') ?? data_get($bar, 'timestamp');
            $rows[] = [
                'ts' => $ts !== null ? (string) $ts : null,
                'high' => (float) data_get($bar, 'high'),
                'low' => (float) data_get($bar, 'low'),
            ];
        }

        return $rows;
    }
}
