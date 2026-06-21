<?php

namespace Tests\Feature\Domain\MarketData\Opportunity;

use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Opportunity\Services\OpportunityEngine;
use App\Domain\MarketData\Opportunity\Services\OpportunityLifecycle;
use App\Domain\MarketData\Opportunity\Services\OpportunityReliabilityService;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\MarketData\Services\MarketFeatureSet;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\OpportunityTestHelpers;
use Tests\TestCase;

class OpportunityDeterminismTest extends TestCase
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
            app(OpportunityReliabilityService::class),
        );
    }

    public function test_same_inputs_produce_an_identical_reading(): void
    {
        $candles = CandleSeriesFactory::uptrend(30);
        $state = $this->marketStateFor($candles);
        $features = $this->featuresFor($candles);
        $reliability = $this->reliabilitySufficient();
        $asOf = $candles[count($candles) - 1]->timestamp;

        $a = $this->engine()->assemble($state, $features, $reliability, null, $asOf, 'NIFTY', Timeframe::M5)->primary;
        $b = $this->engine()->assemble($state, $features, $reliability, null, $asOf, 'NIFTY', Timeframe::M5)->primary;

        $this->assertSame($a->pattern, $b->pattern);
        $this->assertSame($a->name, $b->name);
        $this->assertSame($a->stage, $b->stage);
        $this->assertSame($a->fit, $b->fit);
        $this->assertSame($a->score, $b->score);
        $this->assertSame($a->displayStrength, $b->displayStrength);
        $this->assertSame($a->thesis, $b->thesis);
        $this->assertSame(
            array_map(fn ($e) => $e->label, $a->evidence),
            array_map(fn ($e) => $e->label, $b->evidence),
        );
    }
}
