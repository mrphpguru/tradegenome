<?php

namespace Tests\Feature\Domain\MarketData\Opportunity;

use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Enums\StateDirection;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\OpportunityTestHelpers;
use Tests\TestCase;

class OpportunityDetectorTest extends TestCase
{
    use OpportunityTestHelpers;

    public function test_selects_pullback_continuation_in_a_clean_uptrend(): void
    {
        $candles = CandleSeriesFactory::uptrend(30);

        $detected = $this->detector()->detect($this->marketStateFor($candles), $this->featuresFor($candles));

        $this->assertNotNull($detected);
        $this->assertSame('pullback_continuation', $detected->setup->key);
        $this->assertGreaterThanOrEqual(0.40, $detected->assessment->fit);
    }

    public function test_mse_unknown_short_circuits_to_no_opportunity(): void
    {
        $state = $this->makeState(MarketState::Unknown, reason: 'WARMUP');

        $this->assertNull($this->detector()->detect($state, $this->flatFeatures()));
    }

    public function test_only_state_gated_setups_are_considered(): void
    {
        // A Compression environment can only surface range_expansion (the others are gated out).
        $candles = CandleSeriesFactory::squeeze(40);
        $state = $this->marketStateFor($candles);

        $detected = $this->detector()->detect($state, $this->featuresFor($candles));

        $this->assertNotNull($detected);
        $this->assertSame('range_expansion', $detected->setup->key);
    }

    public function test_below_floor_returns_no_opportunity(): void
    {
        // Compression state but a flat feature vector → range_expansion fit is 0 (< floor).
        $state = $this->makeState(MarketState::Compression, StateDirection::None);

        $this->assertNull($this->detector()->detect($state, $this->flatFeatures()));
    }
}
