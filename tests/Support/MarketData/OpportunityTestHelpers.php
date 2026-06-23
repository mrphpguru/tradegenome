<?php

namespace Tests\Support\MarketData;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketFeatures;
use App\Domain\MarketData\DTOs\MarketStateReading;
use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Enums\StateConfidenceTier;
use App\Domain\MarketData\Enums\StateDirection;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Opportunity\Catalog\OpportunityCatalog;
use App\Domain\MarketData\Opportunity\DTOs\OpportunityReliability;
use App\Domain\MarketData\Opportunity\Enums\ReliabilityTier;
use App\Domain\MarketData\Opportunity\Services\OpportunityDetector;
use App\Domain\MarketData\Opportunity\Services\OpportunityLifecycle;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\MarketData\Services\MarketFeatureSet;
use App\Domain\MarketData\Services\MarketStateEngine;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Domain\MarketData\Services\StateDetectors\CompressionDetector;
use App\Domain\MarketData\Services\StateDetectors\ExpansionDetector;
use App\Domain\MarketData\Services\StateDetectors\RangeBoundDetector;
use App\Domain\MarketData\Services\StateDetectors\TrendingDetector;
use Carbon\CarbonImmutable;

trait OpportunityTestHelpers
{
    protected function catalog(): OpportunityCatalog
    {
        return new OpportunityCatalog;
    }

    protected function detector(): OpportunityDetector
    {
        return new OpportunityDetector($this->catalog());
    }

    protected function lifecycle(): OpportunityLifecycle
    {
        return new OpportunityLifecycle;
    }

    protected function mse(): MarketStateEngine
    {
        return new MarketStateEngine(
            new FakeMarketDataProvider([]),
            new InstrumentProfileRegistry,
            new MarketFeatureSet,
            [new TrendingDetector, new RangeBoundDetector, new ExpansionDetector, new CompressionDetector],
        );
    }

    /** Real MSE classification over a candle fixture (so OE consumes a true state). */
    protected function marketStateFor(array $candles, string $symbol = 'NIFTY'): MarketStateResult
    {
        $profile = (new InstrumentProfileRegistry)->for($symbol);
        $asOf = $candles[count($candles) - 1]->timestamp;

        return $this->mse()->classifyFromCandles($candles, $profile, $asOf, $symbol);
    }

    /** Real feature vector over a candle fixture. */
    protected function featuresFor(array $candles, string $symbol = 'NIFTY'): MarketFeatures
    {
        $profile = (new InstrumentProfileRegistry)->for($symbol);
        $asOf = $candles[count($candles) - 1]->timestamp;

        return (new MarketFeatureSet)->build($candles, $profile, $asOf);
    }

    /** A hand-built MSE result for lifecycle/short-circuit tests. */
    protected function makeState(
        MarketState $state,
        StateDirection $direction = StateDirection::Up,
        ?MarketState $pending = null,
        float $progress = 0.0,
        ?CarbonImmutable $since = null,
        ?string $reason = null,
        float $confidence = 0.8,
    ): MarketStateResult {
        $now = CarbonImmutable::create(2026, 6, 15, 14, 0, 0, 'Asia/Kolkata');

        return new MarketStateResult(
            'NIFTY',
            $now,
            Timeframe::M5,
            new MarketStateReading($state, $direction, $confidence, $confidence, round($confidence * 10, 1), StateConfidenceTier::fromConfidence($confidence), []),
            $pending,
            $progress,
            null,
            $since ?? $now,
            $reason,
            MarketStateResult::VERSION,
        );
    }

    /** A neutral feature vector where every setup scores ~0 (used for floor / NoOpportunity paths). */
    protected function flatFeatures(): MarketFeatures
    {
        return new MarketFeatures(
            barCount: 50,
            lastBarAt: CarbonImmutable::create(2026, 6, 15, 14, 0, 0, 'Asia/Kolkata'),
            atr: 1.0,
            atrPctile: 0.0,
            atrSlope: 0.0,
            netMoveAtr: 0.0,
            directionalRatio: 1.0,   // high efficiency → trend_exhaustion (low-efficiency reading) also scores ~0
            rangeContainment: 0.0,
            boundaryTouchesHi: 0,
            boundaryTouchesLo: 0,
            squeezeRatio: 1.0,       // 1 - squeezeRatio = 0 → range_expansion (Compression) scores 0
            insideBarRun: 0,
            rangeExpansionRatio: 1.0,
            closeTravelRatio: 0.0,
            boundaryHi: 101.0,
            boundaryLo: 99.0,
        );
    }

    protected function reliabilitySufficient(float $winRate = 0.71, int $n = 84, float $avgR = 1.8): OpportunityReliability
    {
        return new OpportunityReliability(
            winRate: $winRate,
            sampleSize: $n,
            needed: 5,
            avgR: $avgR,
            tier: ReliabilityTier::fromSample($n, 5),
            sufficient: true,
        );
    }

    protected function reliabilityInsufficient(int $n = 2): OpportunityReliability
    {
        return OpportunityReliability::insufficient($n, 5);
    }
}
