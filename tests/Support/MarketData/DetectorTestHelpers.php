<?php

namespace Tests\Support\MarketData;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\InstrumentProfile;
use App\Domain\MarketData\DTOs\MarketFeatures;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\MarketData\Services\MarketFeatureSet;

/** Shared helpers for the per-detector tests. */
trait DetectorTestHelpers
{
    protected function profile(): InstrumentProfile
    {
        return (new InstrumentProfileRegistry)->for('NIFTY');
    }

    /** @param array<int, Candle> $candles */
    protected function featuresFor(array $candles): MarketFeatures
    {
        return (new MarketFeatureSet)->build($candles, $this->profile(), $candles[count($candles) - 1]->timestamp);
    }
}
