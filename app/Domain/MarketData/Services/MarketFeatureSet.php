<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\InstrumentProfile;
use App\Domain\MarketData\DTOs\MarketFeatures;
use Carbon\CarbonImmutable;

/**
 * MSE-1A · the ONLY place market math lives. Turns raw candles into the normalized,
 * instrument-agnostic feature vector the detectors consume. Pure: no I/O, no clock
 * (the timestamp comes from the candles). Indicators are derived here, never stored
 * (marketdataarchitecture.md). Float math throughout — these are statistical
 * features, not money, so bcmath truncation does not apply.
 *
 * Notes on the (deliberately simple, hand-verifiable) definitions:
 *  - ATR = simple mean of true range over `atrPeriod` (not Wilder smoothing).
 *  - Percentiles = fraction of the lookback series ≤ the current value.
 *  - All ratios/percentiles are scale-invariant ⇒ the same thresholds fit any price.
 */
final class MarketFeatureSet
{
    /** @param array<int, Candle> $candles ascending by timestamp */
    public function build(array $candles, InstrumentProfile $profile, CarbonImmutable $asOf): MarketFeatures
    {
        $candles = $this->sorted($candles);
        $n = count($candles);

        if ($n < 2) {
            return new MarketFeatures(
                barCount: $n,
                lastBarAt: $n > 0 ? $candles[$n - 1]->timestamp : null,
                atr: 0.0, atrPctile: 0.5, atrSlope: 0.0, netMoveAtr: 0.0,
                directionalRatio: 0.0, rangeContainment: 1.0,
                boundaryTouchesHi: 0, boundaryTouchesLo: 0,
                squeezeRatio: 0.5, insideBarRun: 0, rangeExpansionRatio: 1.0,
                closeTravelRatio: 0.0, boundaryHi: 0.0, boundaryLo: 0.0,
            );
        }

        $high = array_map(static fn (Candle $c) => (float) $c->high, $candles);
        $low = array_map(static fn (Candle $c) => (float) $c->low, $candles);
        $close = array_map(static fn (Candle $c) => (float) $c->close, $candles);
        $last = $n - 1;

        $tr = $this->trueRanges($high, $low, $close);          // index 1..n-1
        $atrSeries = $this->atrSeries($tr, $profile->atrPeriod); // idx => atr
        $atr = $this->currentAtr($atrSeries, $tr);

        // ── direction axis ──────────────────────────────────────────────
        $lookback = min($profile->trendLookback, $last);
        $net = $close[$last] - $close[$last - $lookback];
        $netMoveAtr = $atr > 0 ? $net / $atr : 0.0;

        $sumSteps = 0.0;
        for ($i = $last - $lookback + 1; $i <= $last; $i++) {
            $sumSteps += abs($close[$i] - $close[$i - 1]);
        }
        $directionalRatio = $sumSteps > 0 ? min(1.0, abs($net) / $sumSteps) : 0.0;

        // ── range / boundaries over the lookback window ─────────────────
        $winFrom = $last - $lookback;
        $boundaryHi = max(array_slice($high, $winFrom, $lookback + 1));
        $boundaryLo = min(array_slice($low, $winFrom, $lookback + 1));
        $band = $boundaryHi - $boundaryLo;
        $rangeContainment = $band > 0 ? max(0.0, min(1.0, 1 - abs($net) / $band)) : 1.0;
        $closeTravelRatio = $band > 0 ? $sumSteps / $band : 0.0;

        $tolerance = $band * 0.10;
        $touchesHi = 0;
        $touchesLo = 0;
        for ($i = $winFrom; $i <= $last; $i++) {
            if ($high[$i] >= $boundaryHi - $tolerance) {
                $touchesHi++;
            }
            if ($low[$i] <= $boundaryLo + $tolerance) {
                $touchesLo++;
            }
        }

        // ── volatility axis ─────────────────────────────────────────────
        $atrPctile = $this->percentile($this->trailing($atrSeries, $profile->atrPctileLookback), $atr);
        $atrSlope = $this->atrSlope($atrSeries, $profile->atrPeriod);

        $squeezeSeries = $this->bandWidthSeries($high, $low, $close, $profile->atrPeriod);
        $squeezeRatio = $this->percentile(
            $this->trailing($squeezeSeries, $profile->atrPctileLookback),
            $squeezeSeries[array_key_last($squeezeSeries)] ?? 0.0,
        );

        $insideBarRun = $this->insideBarRun($high, $low);
        $rangeExpansionRatio = $this->rangeExpansionRatio($high, $low, max(2, intdiv($profile->trendLookback, 2)));

        return new MarketFeatures(
            barCount: $n,
            lastBarAt: $candles[$last]->timestamp,
            atr: $atr,
            atrPctile: $atrPctile,
            atrSlope: $atrSlope,
            netMoveAtr: $netMoveAtr,
            directionalRatio: $directionalRatio,
            rangeContainment: $rangeContainment,
            boundaryTouchesHi: $touchesHi,
            boundaryTouchesLo: $touchesLo,
            squeezeRatio: $squeezeRatio,
            insideBarRun: $insideBarRun,
            rangeExpansionRatio: $rangeExpansionRatio,
            closeTravelRatio: $closeTravelRatio,
            boundaryHi: $boundaryHi,
            boundaryLo: $boundaryLo,
        );
    }

    /** @param array<int, Candle> $candles */
    private function sorted(array $candles): array
    {
        $candles = array_values($candles);
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);

        return $candles;
    }

    /**
     * True range per bar, keyed by bar index (1..n-1).
     *
     * @param array<int, float> $high
     * @param array<int, float> $low
     * @param array<int, float> $close
     * @return array<int, float>
     */
    private function trueRanges(array $high, array $low, array $close): array
    {
        $tr = [];
        for ($i = 1, $n = count($high); $i < $n; $i++) {
            $tr[$i] = max(
                $high[$i] - $low[$i],
                abs($high[$i] - $close[$i - 1]),
                abs($low[$i] - $close[$i - 1]),
            );
        }

        return $tr;
    }

    /**
     * Rolling ATR (simple mean of TR) keyed by bar index, defined once `period` TRs exist.
     *
     * @param array<int, float> $tr
     * @return array<int, float>
     */
    private function atrSeries(array $tr, int $period): array
    {
        $indices = array_keys($tr);
        $series = [];
        $count = count($indices);
        for ($p = $period - 1; $p < $count; $p++) {
            $slice = array_slice($tr, $p - $period + 1, $period, true);
            $series[$indices[$p]] = array_sum($slice) / $period;
        }

        return $series;
    }

    /**
     * Current ATR — last rolling value, or the mean of available TR when there are
     * fewer than `period` bars (so ATR is always defined for n ≥ 2).
     *
     * @param array<int, float> $atrSeries
     * @param array<int, float> $tr
     */
    private function currentAtr(array $atrSeries, array $tr): float
    {
        if ($atrSeries !== []) {
            return $atrSeries[array_key_last($atrSeries)];
        }

        return $tr !== [] ? array_sum($tr) / count($tr) : 0.0;
    }

    /** Signed slope: current ATR minus the ATR `period` bars earlier. */
    private function atrSlope(array $atrSeries, int $period): float
    {
        if (count($atrSeries) < 2) {
            return 0.0;
        }
        $values = array_values($atrSeries);
        $current = $values[count($values) - 1];
        $earlierIdx = max(0, count($values) - 1 - $period);

        return $current - $values[$earlierIdx];
    }

    /**
     * Rolling normalized band width (high-low range over `window`, ÷ close), keyed by bar index.
     *
     * @return array<int, float>
     */
    private function bandWidthSeries(array $high, array $low, array $close, int $window): array
    {
        $series = [];
        $n = count($high);
        for ($i = $window - 1; $i < $n; $i++) {
            $hi = max(array_slice($high, $i - $window + 1, $window));
            $lo = min(array_slice($low, $i - $window + 1, $window));
            $series[$i] = $close[$i] > 0 ? ($hi - $lo) / $close[$i] : 0.0;
        }

        return $series;
    }

    /** Consecutive narrowing-range bars at the tail (high-low shrinking bar over bar). */
    private function insideBarRun(array $high, array $low): int
    {
        $run = 0;
        for ($i = count($high) - 1; $i >= 1; $i--) {
            $current = $high[$i] - $low[$i];
            $previous = $high[$i - 1] - $low[$i - 1];
            // Relative tolerance: equal-range bars must not count as "narrowing" (and the
            // comparison must be scale-invariant — float noise from price formatting can
            // otherwise flip a tie at one price scale but not another).
            if ($current < $previous * (1 - 1e-9)) {
                $run++;
            } else {
                break;
            }
        }

        return $run;
    }

    /** Recent range ÷ prior range over two adjacent windows of `k` bars (>1 = expanding). */
    private function rangeExpansionRatio(array $high, array $low, int $k): float
    {
        $n = count($high);
        if ($n < $k + 1) {
            return 1.0;
        }
        $recentHi = max(array_slice($high, $n - $k, $k));
        $recentLo = min(array_slice($low, $n - $k, $k));
        $priorCount = min($k, $n - $k);
        $priorHi = max(array_slice($high, $n - $k - $priorCount, $priorCount));
        $priorLo = min(array_slice($low, $n - $k - $priorCount, $priorCount));
        $prior = $priorHi - $priorLo;

        return $prior > 0 ? ($recentHi - $recentLo) / $prior : 1.0;
    }

    /**
     * Last `count` values of a series.
     *
     * @param array<int, float> $series
     * @return array<int, float>
     */
    private function trailing(array $series, int $count): array
    {
        return array_slice(array_values($series), -$count);
    }

    /**
     * Fraction of `values` ≤ `current` (0..1). Neutral 0.5 when the series is too thin
     * to rank meaningfully.
     *
     * @param array<int, float> $values
     */
    private function percentile(array $values, float $current): float
    {
        $total = count($values);
        if ($total < 2) {
            return 0.5;
        }
        // Relative tolerance: a near-constant series carries float noise that must not
        // change the rank, and the comparison must stay scale-invariant (×100 prices
        // ⇒ same percentile). Both are satisfied by a tolerance proportional to magnitude.
        $tolerance = abs($current) * 1e-9 + 1e-12;
        $atOrBelow = 0;
        foreach ($values as $v) {
            if ($v <= $current + $tolerance) {
                $atOrBelow++;
            }
        }

        return $atOrBelow / $total;
    }
}
