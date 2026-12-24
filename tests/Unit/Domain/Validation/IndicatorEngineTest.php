<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\StrategyCompiler\Blocks\MarkMath;
use App\Domain\Validation\Indicators\IndicatorEngine;
use App\Domain\Validation\Strategy\IndicatorSpec;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class IndicatorEngineTest extends TestCase
{
    /** @param array<int, array{float,float,float,float,float}> $ohlcv (o,h,l,c,v) */
    private function bars(array $ohlcv, string $start = '2026-06-10 09:15:00', string $step = 'day'): array
    {
        $ts = CarbonImmutable::parse($start);

        return array_map(function ($r) use (&$ts, $step) {
            $bar = new Bar($ts, $r[0], $r[1], $r[2], $r[3], $r[4]);
            $ts = $step === 'day' ? $ts->addDay() : $ts->addMinute();

            return $bar;
        }, $ohlcv);
    }

    private function closeBars(array $closes): array
    {
        return $this->bars(array_map(fn ($c) => [$c, $c, $c, $c, 1.0], $closes));
    }

    private function engine(): IndicatorEngine
    {
        return new IndicatorEngine;
    }

    public function test_sma(): void
    {
        $out = $this->engine()->compute(new IndicatorSpec('sma3', 'sma', 'close', 3), $this->closeBars([1, 2, 3, 4, 5]));
        $this->assertNull($out[0]);
        $this->assertNull($out[1]);
        $this->assertSame([2.0, 3.0, 4.0], [$out[2], $out[3], $out[4]]);
    }

    public function test_ema_seed_and_recursion(): void
    {
        // the library EMA: period 2 on [1,2,3] seeds SMA(1,2)=1.5 at idx1; idx2 = 3*0.6667 + 1.5*0.3333 = 2.5
        $raw = MarkMath::ema([1, 2, 3], 2);
        $this->assertNull($raw[0]);
        $this->assertEqualsWithDelta(1.5, $raw[1], 0.0001);
        $this->assertEqualsWithDelta(2.5, $raw[2], 0.0001);
        // the workspace uses it after the library warm-up (5 × period candles)
        $closes = range(1, 12);
        $out = $this->engine()->compute(new IndicatorSpec('ema2', 'ema', 'close', 2), $this->closeBars($closes));
        $this->assertNull($out[8]);
        $this->assertEqualsWithDelta(MarkMath::ema($closes, 2)[9], $out[9], 0.0001);
    }

    public function test_rsi_extremes(): void
    {
        // library warm-up: 10 × period candles
        $up = $this->engine()->compute(new IndicatorSpec('rsi3', 'rsi', 'close', 3), $this->closeBars(range(1, 40)));
        $down = $this->engine()->compute(new IndicatorSpec('rsi3', 'rsi', 'close', 3), $this->closeBars(range(40, 1)));
        $this->assertNull($up[28]);
        $this->assertSame(100.0, $up[29]);   // only gains → RSI 100
        $this->assertSame(0.0, $down[29]);   // only losses → RSI 0
    }

    public function test_atr_constant_range(): void
    {
        // every bar high=2 low=0 close=1 → TR=2 throughout → Wilder ATR=2 after the library warm-up (10 × period)
        $bars = $this->bars(array_fill(0, 25, [1, 2, 0, 1, 1]));
        $out = $this->engine()->compute(new IndicatorSpec('atr2', 'atr', 'close', 2), $bars);
        $this->assertNull($out[18]);
        $this->assertEqualsWithDelta(2.0, $out[19], 0.0001);
    }

    public function test_vwap_accumulates_and_resets_each_session(): void
    {
        $bars = [
            new Bar(CarbonImmutable::parse('2026-06-10 09:15'), 10, 10, 10, 10, 1),  // day1: tp 10 → vwap 10
            new Bar(CarbonImmutable::parse('2026-06-10 09:16'), 20, 20, 20, 20, 1),  // day1: tp 20 → vwap 15
            new Bar(CarbonImmutable::parse('2026-06-11 09:15'), 30, 30, 30, 30, 1),  // day2: resets → vwap 30
        ];
        $out = $this->engine()->compute(new IndicatorSpec('vwap', 'vwap'), $bars);
        $this->assertEqualsWithDelta(10.0, $out[0], 0.0001);
        $this->assertEqualsWithDelta(15.0, $out[1], 0.0001);
        $this->assertEqualsWithDelta(30.0, $out[2], 0.0001); // session reset on the new day
    }
}
