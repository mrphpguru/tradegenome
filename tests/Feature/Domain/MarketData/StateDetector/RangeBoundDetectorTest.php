<?php

namespace Tests\Feature\Domain\MarketData\StateDetector;

use App\Domain\MarketData\Services\StateDetectors\RangeBoundDetector;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\DetectorTestHelpers;
use Tests\TestCase;

class RangeBoundDetectorTest extends TestCase
{
    use DetectorTestHelpers;

    public function test_range_fires(): void
    {
        $r = (new RangeBoundDetector)->detect($this->featuresFor(CandleSeriesFactory::range(32)), $this->profile());

        $this->assertGreaterThan(0.7, $r->fit);
    }

    public function test_uptrend_does_not_fire(): void
    {
        $r = (new RangeBoundDetector)->detect($this->featuresFor(CandleSeriesFactory::uptrend(30)), $this->profile());

        $this->assertLessThan(0.5, $r->fit);
    }
}
