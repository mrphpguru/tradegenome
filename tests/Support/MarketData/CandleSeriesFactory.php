<?php

namespace Tests\Support\MarketData;

use App\Domain\MarketData\DTOs\Candle;
use Carbon\CarbonImmutable;

/**
 * Deterministic synthetic candle shapes for MSE-1A tests. No randomness — every
 * shape is a closed-form sequence so the engine's output is reproducible. `base`
 * and `unit` let a test rescale prices (the ×100 instrument-agnosticism guard).
 * 5-minute bars from a fixed start.
 */
final class CandleSeriesFactory
{
    public static function start(): CarbonImmutable
    {
        return CarbonImmutable::create(2026, 6, 15, 9, 15, 0, 'Asia/Kolkata');
    }

    /** Strong, efficient up move — every bar steps in the same direction. */
    public static function uptrend(int $bars = 30, float $base = 100, float $unit = 1, ?CarbonImmutable $start = null): array
    {
        return self::drift($bars, $base, $unit, +1, $start);
    }

    /** Strong, efficient down move. */
    public static function downtrend(int $bars = 30, float $base = 100, float $unit = 1, ?CarbonImmutable $start = null): array
    {
        return self::drift($bars, $base, $unit, -1, $start);
    }

    /** Oscillation between two levels — no net progress, both edges tested. */
    public static function range(int $bars = 32, float $base = 100, float $unit = 1, ?CarbonImmutable $start = null): array
    {
        $amp = 3 * $unit;
        $wick = 0.2 * $unit;
        $pattern = [0, 1, 0, -1]; // sawtooth around base
        $rows = [];
        $prev = $base;
        for ($i = 0; $i < $bars; $i++) {
            $close = $base + $pattern[$i % 4] * $amp;
            $rows[] = self::ohlc($prev, $close, $wick);
            $prev = $close;
        }

        return self::make($rows, $start);
    }

    /** Coiling — bar ranges shrink steadily toward the end; price ~flat. */
    public static function squeeze(int $bars = 40, float $base = 100, float $unit = 1, ?CarbonImmutable $start = null): array
    {
        $maxHalf = 3 * $unit;
        $minHalf = 0.1 * $unit;
        $rows = [];
        for ($i = 0; $i < $bars; $i++) {
            $half = $maxHalf - ($maxHalf - $minHalf) * ($i / max(1, $bars - 1));
            $rows[] = [$base, $base + $half, $base - $half, $base];
        }

        return self::make($rows, $start);
    }

    /** Calm, then a non-directional volatility burst — ranges widen sharply at the tail. */
    public static function burst(int $bars = 40, float $base = 100, float $unit = 1, ?CarbonImmutable $start = null): array
    {
        $calmHalf = 0.1 * $unit;
        $burstHalf = 3 * $unit;
        $burstFrom = $bars - 10;
        $rows = [];
        for ($i = 0; $i < $bars; $i++) {
            if ($i < $burstFrom) {
                $rows[] = [$base, $base + $calmHalf, $base - $calmHalf, $base];
            } else {
                $close = $base + (($i % 2 === 0) ? 0.5 : -0.5) * $unit;
                $rows[] = [$base, $close + $burstHalf, $close - $burstHalf, $close];
            }
        }

        return self::make($rows, $start);
    }

    /**
     * Growing-amplitude oscillation — both "range" (it oscillates) and "expansion"
     * (volatility is rising) partially fit, so no single state dominates cleanly.
     */
    public static function choppy(int $bars = 30, float $base = 100, float $unit = 1, ?CarbonImmutable $start = null): array
    {
        $wick = 0.3 * $unit;
        $rows = [];
        $prev = $base;
        for ($i = 0; $i < $bars; $i++) {
            $amp = (0.5 + 2.0 * ($i / max(1, $bars - 1))) * $unit; // amplitude grows over time
            $sign = ($i % 2 === 0) ? 1 : -1;
            $close = $base + $sign * $amp;
            $rows[] = self::ohlc($prev, $close, $wick);
            $prev = $close;
        }

        return self::make($rows, $start);
    }

    /** Too few bars to classify. */
    public static function warmup(int $bars = 5, float $base = 100, float $unit = 1, ?CarbonImmutable $start = null): array
    {
        return self::drift($bars, $base, $unit, +1, $start);
    }

    private static function drift(int $bars, float $base, float $unit, int $sign, ?CarbonImmutable $start): array
    {
        $step = $sign * $unit;
        $wick = 0.2 * $unit;
        $rows = [];
        $prev = $base;
        for ($i = 0; $i < $bars; $i++) {
            $close = $base + ($i + 1) * $step;
            $rows[] = self::ohlc($prev, $close, $wick);
            $prev = $close;
        }

        return self::make($rows, $start);
    }

    /** open = prior close; wick straddles the open→close body. */
    private static function ohlc(float $open, float $close, float $wick): array
    {
        return [$open, max($open, $close) + $wick, min($open, $close) - $wick, $close];
    }

    /**
     * @param array<int, array{0: float, 1: float, 2: float, 3: float}> $rows  [open, high, low, close]
     * @return array<int, Candle>
     */
    private static function make(array $rows, ?CarbonImmutable $start): array
    {
        $start ??= self::start();
        $candles = [];
        foreach ($rows as $i => [$o, $h, $l, $c]) {
            $candles[] = new Candle(
                timestamp: $start->addMinutes(5 * $i),
                open: self::s($o),
                high: self::s($h),
                low: self::s($l),
                close: self::s($c),
                volume: '1000',
            );
        }

        return $candles;
    }

    private static function s(float $v): string
    {
        return sprintf('%.4f', $v);
    }
}
