<?php

namespace Tests\Feature\Domain\MarketData\StateDetector;

use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Enums\StateDirection;
use App\Domain\MarketData\Services\StateDetectors\TrendingDetector;
use Tests\Support\MarketData\DetectorTestHelpers;
use Tests\TestCase;

class TrendingDetectorTest extends TestCase
{
    use DetectorTestHelpers;

    public function test_clean_uptrend_fires_with_up_direction(): void
    {
        $r = (new TrendingDetector)->detect($this->featuresFor(\Tests\Support\MarketData\CandleSeriesFactory::uptrend(30)), $this->profile());

        $this->assertSame(MarketState::Trending, $r->state);
        $this->assertSame(StateDirection::Up, $r->direction);
        $this->assertGreaterThan(0.8, $r->fit);
    }

    public function test_clean_downtrend_fires_with_down_direction(): void
    {
        $r = (new TrendingDetector)->detect($this->featuresFor(\Tests\Support\MarketData\CandleSeriesFactory::downtrend(30)), $this->profile());

        $this->assertSame(StateDirection::Down, $r->direction);
        $this->assertGreaterThan(0.8, $r->fit);
    }

    public function test_range_does_not_fire(): void
    {
        $r = (new TrendingDetector)->detect($this->featuresFor(\Tests\Support\MarketData\CandleSeriesFactory::range(32)), $this->profile());

        $this->assertLessThan(0.4, $r->fit);
    }
}
