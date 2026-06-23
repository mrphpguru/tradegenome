<?php

namespace Tests\Feature\Domain\MarketData\Opportunity;

use App\Domain\MarketData\Enums\MarketState;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\OpportunityTestHelpers;
use Tests\TestCase;

class OpportunityCatalogTest extends TestCase
{
    use OpportunityTestHelpers;

    public function test_catalog_holds_exactly_the_four_approved_setups(): void
    {
        $keys = array_keys($this->catalog()->all());
        sort($keys);

        $this->assertSame(
            ['breakdown_test', 'pullback_continuation', 'range_expansion', 'trend_exhaustion'],
            $keys,
        );
    }

    public function test_setups_are_gated_to_their_valid_states(): void
    {
        $catalog = $this->catalog();

        $this->assertTrue($catalog->find('pullback_continuation')->appliesTo(MarketState::Trending));
        $this->assertFalse($catalog->find('pullback_continuation')->appliesTo(MarketState::RangeBound));

        $this->assertTrue($catalog->find('range_expansion')->appliesTo(MarketState::Compression));
        $this->assertTrue($catalog->find('range_expansion')->appliesTo(MarketState::Expansion));
        $this->assertFalse($catalog->find('range_expansion')->appliesTo(MarketState::Trending));

        $this->assertTrue($catalog->find('trend_exhaustion')->appliesTo(MarketState::Trending));
        $this->assertTrue($catalog->find('breakdown_test')->appliesTo(MarketState::RangeBound));
    }

    public function test_clean_uptrend_reads_as_pullback_continuation_over_exhaustion(): void
    {
        $candles = CandleSeriesFactory::uptrend(30);
        $state = $this->marketStateFor($candles);
        $features = $this->featuresFor($candles);

        $pullback = $this->catalog()->find('pullback_continuation')->assess($state, $features);
        $exhaustion = $this->catalog()->find('trend_exhaustion')->assess($state, $features);

        $this->assertGreaterThan($exhaustion->fit, $pullback->fit);
        $this->assertGreaterThanOrEqual(0.4, $pullback->fit);
    }

    public function test_all_fits_are_normalised(): void
    {
        $candles = CandleSeriesFactory::uptrend(30);
        $state = $this->marketStateFor($candles);
        $features = $this->featuresFor($candles);

        foreach ($this->catalog()->all() as $setup) {
            $fit = $setup->assess($state, $features)->fit;
            $this->assertGreaterThanOrEqual(0.0, $fit);
            $this->assertLessThanOrEqual(1.0, $fit);
        }
    }
}
