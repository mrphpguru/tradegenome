<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\InstrumentProfile;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\MarketData\Services\MarketFeatureSet;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\TestCase;

class MarketFeatureSetTest extends TestCase
{
    private MarketFeatureSet $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->features = new MarketFeatureSet;
    }

    /** A tiny profile so a 4-bar series exercises the math with hand-checkable periods. */
    private function tinyProfile(): InstrumentProfile
    {
        return new InstrumentProfile(
            symbol: 'TST', assetClass: 'index', market: Market::NSE, workingTimeframe: Timeframe::M5,
            atrPeriod: 2, atrPctileLookback: 10, trendLookback: 3, trendMoveAtr: 1.5,
            rangeContainMin: 0.6, squeezePctileMax: 0.2, minInsideBars: 3, warmupBars: 2,
            staleAfterMinutes: 15, dwellBars: 2, switchMargin: 0.05,
            trendingWeights: ['move' => 0.5, 'efficiency' => 0.5],
            rangeWeights: ['containment' => 0.35, 'noProgress' => 0.30, 'touches' => 0.20, 'inefficiency' => 0.15],
            expansionWeights: ['vol' => 0.4, 'rising' => 0.3, 'expanding' => 0.3],
            compressionWeights: ['squeeze' => 0.4, 'lowVol' => 0.3, 'insideBars' => 0.3],
        );
    }

    /** @return array<int, Candle> */
    private function bars(array $rows): array
    {
        $t = CandleSeriesFactory::start();
        $out = [];
        foreach ($rows as $i => [$o, $h, $l, $c]) {
            $out[] = new Candle($t->addMinutes(5 * $i), (string) $o, (string) $h, (string) $l, (string) $c, '1');
        }

        return $out;
    }

    public function test_atr_efficiency_and_net_move_match_hand_computed_values(): void
    {
        // closes 100→102→103→104; each TR = 2 (see doc). atrPeriod 2 ⇒ ATR = 2.
        $candles = $this->bars([
            [100, 101, 99, 100],
            [100, 102, 100, 102],
            [102, 103, 101, 103],
            [103, 104, 102, 104],
        ]);

        $f = $this->features->build($candles, $this->tinyProfile(), CandleSeriesFactory::start());

        $this->assertSame(4, $f->barCount);
        $this->assertEqualsWithDelta(2.0, $f->atr, 0.0001);
        $this->assertEqualsWithDelta(2.0, $f->netMoveAtr, 0.0001); // net 4 / atr 2
        $this->assertEqualsWithDelta(1.0, $f->directionalRatio, 0.0001); // perfectly efficient
    }

    public function test_flat_series_does_not_divide_by_zero(): void
    {
        $rows = [];
        for ($i = 0; $i < 25; $i++) {
            $rows[] = [100, 100, 100, 100];
        }

        $f = $this->features->build($this->bars($rows), $this->registryProfile(), CandleSeriesFactory::start());

        $this->assertSame(0.0, $f->atr);
        $this->assertSame(0.0, $f->directionalRatio);
        $this->assertSame(1.0, $f->rangeContainment);
    }

    public function test_fewer_than_two_bars_returns_neutral_features(): void
    {
        $f = $this->features->build($this->bars([[100, 101, 99, 100]]), $this->registryProfile(), CandleSeriesFactory::start());

        $this->assertSame(1, $f->barCount);
        $this->assertNotNull($f->lastBarAt);
    }

    public function test_uptrend_shape_is_efficient_and_directional(): void
    {
        $f = $this->build(CandleSeriesFactory::uptrend(30));

        $this->assertGreaterThan(1.5, abs($f->netMoveAtr));
        $this->assertGreaterThan(0.9, $f->directionalRatio);
    }

    public function test_range_shape_is_inefficient_and_contained(): void
    {
        $f = $this->build(CandleSeriesFactory::range(32));

        $this->assertLessThan(0.3, $f->directionalRatio);
        $this->assertGreaterThan(0.6, $f->rangeContainment);
    }

    public function test_squeeze_shape_has_low_volatility_percentile_and_narrowing_bars(): void
    {
        $f = $this->build(CandleSeriesFactory::squeeze(40));

        $this->assertLessThan(0.3, $f->atrPctile);
        $this->assertGreaterThan(0, $f->insideBarRun);
    }

    public function test_burst_shape_has_high_volatility_percentile_and_expanding_range(): void
    {
        $f = $this->build(CandleSeriesFactory::burst(40));

        $this->assertGreaterThan(0.7, $f->atrPctile);
        $this->assertGreaterThan(1.0, $f->rangeExpansionRatio);
    }

    /** Scale-invariance at the feature level: ×100 prices ⇒ identical normalized vector. */
    public function test_features_are_scale_invariant(): void
    {
        $small = $this->build(CandleSeriesFactory::uptrend(30, 100, 1));
        $large = $this->build(CandleSeriesFactory::uptrend(30, 10000, 100));

        $this->assertEqualsWithDelta($small->netMoveAtr, $large->netMoveAtr, 0.0001);
        $this->assertEqualsWithDelta($small->directionalRatio, $large->directionalRatio, 0.0001);
        $this->assertEqualsWithDelta($small->atrPctile, $large->atrPctile, 0.0001);
        $this->assertEqualsWithDelta($small->rangeExpansionRatio, $large->rangeExpansionRatio, 0.0001);
    }

    private function registryProfile(): InstrumentProfile
    {
        return (new InstrumentProfileRegistry)->for('NIFTY');
    }

    /** @param array<int, Candle> $candles */
    private function build(array $candles): \App\Domain\MarketData\DTOs\MarketFeatures
    {
        return $this->features->build($candles, $this->registryProfile(), $candles[count($candles) - 1]->timestamp);
    }
}
