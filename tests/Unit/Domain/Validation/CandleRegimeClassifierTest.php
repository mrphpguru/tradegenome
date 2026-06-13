<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Services\CandleRegimeClassifier;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class CandleRegimeClassifierTest extends TestCase
{
    /** @param array<int, array{float,float,float,float}> $ohlc */
    private function bars(array $ohlc): array
    {
        $ts = CarbonImmutable::parse('2026-06-10 00:00:00');

        return array_map(function ($r) use (&$ts) {
            $bar = new Bar($ts, $r[0], $r[1], $r[2], $r[3]);
            $ts = $ts->addDay();

            return $bar;
        }, $ohlc);
    }

    public function test_classifies_each_regime(): void
    {
        $c = new CandleRegimeClassifier;

        // net +5% → trending up
        $this->assertSame(Regime::TrendingUp, $c->classify($this->bars([[100, 101, 99, 100], [100, 106, 100, 105]])));
        // net -5% → trending down
        $this->assertSame(Regime::TrendingDown, $c->classify($this->bars([[100, 101, 99, 100], [100, 100, 94, 95]])));
        // net ~0, range ~3% → volatile
        $this->assertSame(Regime::Volatile, $c->classify($this->bars([[100, 103, 100, 100], [100, 100, 97, 100]])));
        // net ~0, range ~0.2% → low volatility
        $this->assertSame(Regime::LowVolatility, $c->classify($this->bars([[100, 100.1, 99.9, 100], [100, 100.1, 99.9, 100]])));
        // net ~0, range ~1% → range bound
        $this->assertSame(Regime::RangeBound, $c->classify($this->bars([[100, 100.6, 99.6, 100], [100, 100.5, 99.7, 100]])));
        // < 2 bars → unknown
        $this->assertSame(Regime::Unknown, $c->classify($this->bars([[100, 101, 99, 100]])));
    }
}
