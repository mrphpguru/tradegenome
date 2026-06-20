<?php

namespace App\Domain\MarketData\Services\StateDetectors;

use App\Domain\MarketData\Contracts\StateDetector;
use App\Domain\MarketData\DTOs\InstrumentProfile;
use App\Domain\MarketData\DTOs\MarketFeatures;
use App\Domain\MarketData\DTOs\MarketStateReading;
use App\Domain\MarketData\DTOs\StateEvidence;
use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Enums\StateDirection;

/**
 * MSE-1A · range/volatility rising vs the instrument's own recent baseline. Fit =
 * volatility percentile × rising × recent-range-over-baseline. Directionless.
 */
final class ExpansionDetector implements StateDetector
{
    public function detect(MarketFeatures $features, InstrumentProfile $profile): MarketStateReading
    {
        $w = $profile->expansionWeights;

        $vol = $features->atrPctile;
        $rising = $features->atrSlope > 0 ? 1.0 : 0.0;
        $expanding = min(1.0, max(0.0, $features->rangeExpansionRatio - 1));

        $fit = $w['vol'] * $vol + $w['rising'] * $rising + $w['expanding'] * $expanding;

        $evidence = [
            new StateEvidence(sprintf('Volatility in the %dth percentile', (int) round($vol * 100)), $w['vol'] * $vol),
            new StateEvidence(sprintf('Range %.1f× the prior baseline', $features->rangeExpansionRatio), $w['expanding'] * $expanding),
        ];

        return MarketStateReading::fromFit(MarketState::Expansion, StateDirection::None, $fit, $evidence);
    }

    public function state(): MarketState
    {
        return MarketState::Expansion;
    }
}
