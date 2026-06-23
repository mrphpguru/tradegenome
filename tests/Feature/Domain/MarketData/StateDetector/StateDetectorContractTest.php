<?php

namespace Tests\Feature\Domain\MarketData\StateDetector;

use App\Domain\MarketData\Contracts\StateDetector;
use App\Domain\MarketData\Services\StateDetectors\CompressionDetector;
use App\Domain\MarketData\Services\StateDetectors\ExpansionDetector;
use App\Domain\MarketData\Services\StateDetectors\RangeBoundDetector;
use App\Domain\MarketData\Services\StateDetectors\TrendingDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\DetectorTestHelpers;
use Tests\TestCase;

class StateDetectorContractTest extends TestCase
{
    use DetectorTestHelpers;

    /** @return array<int, array{0: StateDetector}> */
    public static function detectors(): array
    {
        return [
            [new TrendingDetector],
            [new RangeBoundDetector],
            [new ExpansionDetector],
            [new CompressionDetector],
        ];
    }

    #[DataProvider('detectors')]
    public function test_detector_returns_a_reading_for_the_state_it_owns(StateDetector $detector): void
    {
        $reading = $detector->detect($this->featuresFor(CandleSeriesFactory::uptrend(30)), $this->profile());

        $this->assertSame($detector->state(), $reading->state);
        $this->assertGreaterThanOrEqual(0.0, $reading->fit);
        $this->assertLessThanOrEqual(1.0, $reading->fit);
    }
}
