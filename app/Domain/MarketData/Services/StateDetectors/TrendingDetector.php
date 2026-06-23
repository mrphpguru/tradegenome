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
 * MSE-1A · sustained, efficient directional progress. Fit = net move (in ATR units)
 * × directional efficiency. Direction from the sign of the net move.
 */
final class TrendingDetector implements StateDetector
{
    public function detect(MarketFeatures $features, InstrumentProfile $profile): MarketStateReading
    {
        $w = $profile->trendingWeights;

        $move = min(1.0, abs($features->netMoveAtr) / max(0.0001, $profile->trendMoveAtr));
        $efficiency = $features->directionalRatio;

        $fit = $w['move'] * $move + $w['efficiency'] * $efficiency;

        $direction = match (true) {
            $features->netMoveAtr > 0 => StateDirection::Up,
            $features->netMoveAtr < 0 => StateDirection::Down,
            default                   => StateDirection::None,
        };

        $evidence = [
            new StateEvidence(
                sprintf('Net move %.1f× ATR over %d bars', $features->netMoveAtr, $profile->trendLookback),
                $w['move'] * $move,
            ),
            new StateEvidence(
                sprintf('Directional efficiency %.2f', $features->directionalRatio),
                $w['efficiency'] * $efficiency,
            ),
        ];

        return MarketStateReading::fromFit(MarketState::Trending, $direction, $fit, $evidence);
    }

    public function state(): MarketState
    {
        return MarketState::Trending;
    }
}
