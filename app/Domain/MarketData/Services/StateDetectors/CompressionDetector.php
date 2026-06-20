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
 * MSE-1A · coiling — band width and volatility contracting, bars narrowing. Fit =
 * squeeze (low band-width percentile) × low volatility × consecutive narrowing bars.
 * Directionless.
 */
final class CompressionDetector implements StateDetector
{
    public function detect(MarketFeatures $features, InstrumentProfile $profile): MarketStateReading
    {
        $w = $profile->compressionWeights;

        $squeeze = 1 - $features->squeezeRatio;
        $lowVol = 1 - $features->atrPctile;
        $insideBars = min(1.0, $features->insideBarRun / max(1, $profile->minInsideBars));

        $fit = $w['squeeze'] * $squeeze + $w['lowVol'] * $lowVol + $w['insideBars'] * $insideBars;

        $evidence = [
            new StateEvidence(sprintf('Band width in the %dth percentile', (int) round($features->squeezeRatio * 100)), $w['squeeze'] * $squeeze),
            new StateEvidence(sprintf('%d narrowing bars', $features->insideBarRun), $w['insideBars'] * $insideBars),
        ];

        return MarketStateReading::fromFit(MarketState::Compression, StateDirection::None, $fit, $evidence);
    }

    public function state(): MarketState
    {
        return MarketState::Compression;
    }
}
