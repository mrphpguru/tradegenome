<?php

namespace App\Domain\MarketData\Contracts;

use App\Domain\MarketData\DTOs\InstrumentProfile;
use App\Domain\MarketData\DTOs\MarketFeatures;
use App\Domain\MarketData\DTOs\MarketStateReading;
use App\Domain\MarketData\Enums\MarketState;

/**
 * MSE-1A · strategy interface for one state's detector. Pure: given the normalized
 * feature vector + the instrument profile, return a fit (0..1) + evidence for the
 * single state this detector owns. No I/O, no clock, no raw prices.
 */
interface StateDetector
{
    public function detect(MarketFeatures $features, InstrumentProfile $profile): MarketStateReading;

    /** The state this detector is responsible for. */
    public function state(): MarketState;
}
