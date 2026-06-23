<?php

namespace Tests\Feature\Domain\MarketData\StateDetector;

use App\Domain\MarketData\Services\StateDetectors\CompressionDetector;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\DetectorTestHelpers;
use Tests\TestCase;

class CompressionDetectorTest extends TestCase
{
    use DetectorTestHelpers;

    public function test_squeeze_fires(): void
    {
        $r = (new CompressionDetector)->detect($this->featuresFor(CandleSeriesFactory::squeeze(40)), $this->profile());

        $this->assertGreaterThan(0.6, $r->fit);
    }

    public function test_burst_does_not_fire(): void
    {
        $r = (new CompressionDetector)->detect($this->featuresFor(CandleSeriesFactory::burst(40)), $this->profile());

        $this->assertLessThan(0.4, $r->fit);
    }
}
