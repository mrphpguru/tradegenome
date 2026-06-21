<?php

namespace Tests\Feature\Domain\MarketData\Opportunity;

use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Opportunity\Services\OpportunityEngine;
use App\Domain\MarketData\Opportunity\Services\OpportunityLifecycle;
use App\Domain\MarketData\Opportunity\Services\OpportunityReliabilityService;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\MarketData\Services\MarketFeatureSet;
use App\Livewire\Market\Support\OpportunityPresenter;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\OpportunityTestHelpers;
use Tests\TestCase;

/**
 * OE-1 · every trader-facing string the engine and presenter can produce must be
 * factual and descriptive — no advice, causal, judgmental or transactional language.
 */
class OpportunityVocabularyTest extends TestCase
{
    use OpportunityTestHelpers;

    private const FORBIDDEN = [
        'because', 'should', 'aggressive', 'disciplined', 'favorable', 'reliable', 'guaranteed',
        'buy', 'sell', 'good', 'bad', 'causes', 'tend', 'habit', 'must', 'will ',
    ];

    private function assertClean(string $s): void
    {
        $lower = strtolower($s);
        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsString($word, $lower, "Forbidden vocabulary in: \"$s\"");
        }
    }

    public function test_all_catalog_thesis_and_evidence_are_clean(): void
    {
        foreach ($this->catalog()->all() as $setup) {
            foreach ($setup->validStates as $state) {
                $stateResult = $this->makeState($state);
                $assessment = $setup->assess($stateResult, $this->flatFeatures());

                $this->assertClean($assessment->thesis);
                foreach ($assessment->evidence as $evidence) {
                    $this->assertClean($evidence->label);
                }
            }
        }
    }

    public function test_presenter_outputs_are_clean(): void
    {
        $candles = CandleSeriesFactory::uptrend(30);
        $engine = new OpportunityEngine(
            $this->mse(), new FakeMarketDataProvider([]), new InstrumentProfileRegistry,
            new MarketFeatureSet, $this->detector(), new OpportunityLifecycle,
            app(OpportunityReliabilityService::class),
        );
        $result = $engine->assemble(
            $this->marketStateFor($candles), $this->featuresFor($candles), $this->reliabilitySufficient(), null,
            $candles[count($candles) - 1]->timestamp, 'NIFTY', Timeframe::M5,
        );

        $presenter = new OpportunityPresenter;

        $this->assertClean($presenter->name($result));
        $this->assertClean($presenter->pattern($result));
        $this->assertClean((string) $presenter->thesis($result));
        $this->assertClean($presenter->reliability($result));
        $this->assertClean((string) $presenter->stage($result));
        foreach ($presenter->evidence($result) as $line) {
            $this->assertClean($line);
        }
    }
}
