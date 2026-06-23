<?php

namespace Tests\Feature\Domain\MarketData\Opportunity;

use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Opportunity\Enums\OpportunityStage;
use App\Domain\MarketData\Opportunity\Services\OpportunityEngine;
use App\Domain\MarketData\Opportunity\Services\OpportunityLifecycle;
use App\Domain\MarketData\Opportunity\Services\OpportunityReliabilityService;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\MarketData\Services\MarketFeatureSet;
use Carbon\CarbonImmutable;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\OpportunityTestHelpers;
use Tests\TestCase;

class OpportunityEngineTest extends TestCase
{
    use OpportunityTestHelpers;

    private function engine(): OpportunityEngine
    {
        return new OpportunityEngine(
            $this->mse(),
            new FakeMarketDataProvider([]),
            new InstrumentProfileRegistry,
            new MarketFeatureSet,
            $this->detector(),
            new OpportunityLifecycle,
            app(OpportunityReliabilityService::class), // stored only; assemble() takes reliability as a param
        );
    }

    public function test_assembles_a_full_opportunity_for_a_clean_uptrend(): void
    {
        $candles = CandleSeriesFactory::uptrend(30);
        $state = $this->marketStateFor($candles);
        $features = $this->featuresFor($candles);

        $result = $this->engine()->assemble(
            $state, $features, $this->reliabilitySufficient(), null,
            $candles[count($candles) - 1]->timestamp, 'NIFTY', Timeframe::M5,
        );

        $this->assertTrue($result->hasOpportunity());
        $this->assertSame('pullback_continuation', $result->primary->pattern);
        $this->assertSame('Pullback Continuation', $result->primary->name);
        $this->assertSame(OpportunityStage::Active, $result->primary->stage);
        $this->assertGreaterThan(0.0, $result->primary->displayStrength);
        $this->assertSame('mse-1a', $result->marketStateRef);
        $this->assertSame('oe-1', $result->engineVersion);
        $this->assertSame([], $result->others); // Other Opportunities deliberately not built
    }

    public function test_mse_unknown_yields_no_opportunity(): void
    {
        $state = $this->makeState(MarketState::Unknown, reason: 'WARMUP');

        $result = $this->engine()->assemble(
            $state, $this->flatFeatures(), $this->reliabilityInsufficient(), null,
            CarbonImmutable::now(), 'NIFTY', Timeframe::M5,
        );

        $this->assertFalse($result->hasOpportunity());
        $this->assertSame('WARMUP', $result->reason);
        $this->assertNull($result->primary);
    }

    public function test_no_setup_above_floor_yields_no_opportunity(): void
    {
        $state = $this->makeState(MarketState::Compression, \App\Domain\MarketData\Enums\StateDirection::None);

        $result = $this->engine()->assemble(
            $state, $this->flatFeatures(), $this->reliabilityInsufficient(), null,
            CarbonImmutable::now(), 'NIFTY', Timeframe::M5,
        );

        $this->assertFalse($result->hasOpportunity());
        $this->assertSame('NO_SETUP', $result->reason);
    }

    public function test_insufficient_reliability_still_produces_an_opportunity_with_neutral_edge(): void
    {
        $candles = CandleSeriesFactory::uptrend(30);

        $result = $this->engine()->assemble(
            $this->marketStateFor($candles), $this->featuresFor($candles), $this->reliabilityInsufficient(), null,
            $candles[count($candles) - 1]->timestamp, 'NIFTY', Timeframe::M5,
        );

        $this->assertTrue($result->hasOpportunity());
        $this->assertFalse($result->primary->reliability->sufficient);
    }
}
