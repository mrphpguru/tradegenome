<?php

namespace Tests\Support\MarketData;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\InstrumentProfile;
use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\MarketData\Services\MarketFeatureSet;
use App\Domain\MarketData\Services\MarketStateEngine;
use App\Domain\MarketData\Services\StateDetectors\CompressionDetector;
use App\Domain\MarketData\Services\StateDetectors\ExpansionDetector;
use App\Domain\MarketData\Services\StateDetectors\RangeBoundDetector;
use App\Domain\MarketData\Services\StateDetectors\TrendingDetector;
use App\Domain\Trades\Enums\Market;

trait EngineTestHelpers
{
    protected function engine(array $seedCandles = []): MarketStateEngine
    {
        return new MarketStateEngine(
            new FakeMarketDataProvider($seedCandles),
            new InstrumentProfileRegistry,
            new MarketFeatureSet,
            [new TrendingDetector, new RangeBoundDetector, new ExpansionDetector, new CompressionDetector],
        );
    }

    /** @param array<int, Candle> $candles */
    protected function classify(array $candles, string $symbol = 'NIFTY', int $asOfOffsetMin = 0): MarketStateResult
    {
        $profile = (new InstrumentProfileRegistry)->for($symbol);
        $asOf = $candles[count($candles) - 1]->timestamp->addMinutes($asOfOffsetMin);

        return $this->engine()->classifyFromCandles($candles, $profile, $asOf, $symbol);
    }

    /** A small profile so short, hand-crafted series exercise hysteresis. */
    protected function tinyProfile(): InstrumentProfile
    {
        return new InstrumentProfile(
            symbol: 'TST', assetClass: 'index', market: Market::NSE, workingTimeframe: Timeframe::M5,
            atrPeriod: 3, atrPctileLookback: 20, trendLookback: 4, trendMoveAtr: 1.0,
            rangeContainMin: 0.6, squeezePctileMax: 0.2, minInsideBars: 3, warmupBars: 6,
            staleAfterMinutes: 1_000_000, dwellBars: 2, switchMargin: 0.0,
            trendingWeights: ['move' => 0.5, 'efficiency' => 0.5],
            rangeWeights: ['containment' => 0.35, 'noProgress' => 0.30, 'touches' => 0.20, 'inefficiency' => 0.15],
            expansionWeights: ['vol' => 0.4, 'rising' => 0.3, 'expanding' => 0.3],
            compressionWeights: ['squeeze' => 0.4, 'lowVol' => 0.3, 'insideBars' => 0.3],
        );
    }

    /** Build candles from a close path (open = prior close, fixed wick). */
    protected function fromCloses(array $closes, float $wick = 0.2): array
    {
        $t = CandleSeriesFactory::start();
        $out = [];
        $prev = $closes[0];
        foreach ($closes as $i => $c) {
            $out[] = new Candle(
                $t->addMinutes(5 * $i),
                sprintf('%.4f', $prev),
                sprintf('%.4f', max($prev, $c) + $wick),
                sprintf('%.4f', min($prev, $c) - $wick),
                sprintf('%.4f', $c),
                '1',
            );
            $prev = $c;
        }

        return $out;
    }
}
