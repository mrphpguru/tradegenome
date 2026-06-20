<?php

namespace Tests\Feature\Domain\MarketData\StateDetector;

use App\Domain\MarketData\Services\StateDetectors\ExpansionDetector;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\DetectorTestHelpers;
use Tests\TestCase;

class ExpansionDetectorTest extends TestCase
{
    use DetectorTestHelpers;

    public function test_burst_fires(): void
    {
        $r = (new ExpansionDetector)->detect($this->featuresFor(CandleSeriesFactory::burst(40)), $this->profile());

        $this->assertGreaterThan(0.6, $r->fit);
    }

    public function test_squeeze_does_not_fire(): void
    {
        $r = (new ExpansionDetector)->detect($this->featuresFor(CandleSeriesFactory::squeeze(40)), $this->profile());

        $this->assertLessThan(0.4, $r->fit);
    }
}
