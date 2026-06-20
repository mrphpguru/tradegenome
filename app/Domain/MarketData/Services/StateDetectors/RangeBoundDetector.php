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
 * MSE-1A · oscillation between two levels with no net progress. Fit = containment ×
 * lack-of-progress × both-edges-tested × inefficiency.
 */
final class RangeBoundDetector implements StateDetector
{
    public function detect(MarketFeatures $features, InstrumentProfile $profile): MarketStateReading
    {
        $w = $profile->rangeWeights;

        $containment = $features->rangeContainment;
        $noProgress = 1 - min(1.0, abs($features->netMoveAtr) / max(0.0001, $profile->trendMoveAtr));
        $touches = min(1.0, min($features->boundaryTouchesHi, $features->boundaryTouchesLo) / 2);
        $inefficiency = 1 - $features->directionalRatio;

        $fit = $w['containment'] * $containment
            + $w['noProgress'] * $noProgress
            + $w['touches'] * $touches
            + $w['inefficiency'] * $inefficiency;

        // A range requires real oscillation — price must travel between the edges.
        // A flat, contracting market satisfies "no progress + contained" but is a
        // squeeze, not a range; the activity gate hands those to the compression detector.
        $activity = min(1.0, $features->closeTravelRatio / 2);
        $fit *= $activity;

        $evidence = [
            new StateEvidence(sprintf('%d%% contained within the range', (int) round($containment * 100)), $w['containment'] * $containment),
            new StateEvidence(sprintf('Net move %.1f× ATR', $features->netMoveAtr), $w['noProgress'] * $noProgress),
            new StateEvidence(sprintf('Edges tested: %d high, %d low', $features->boundaryTouchesHi, $features->boundaryTouchesLo), $w['touches'] * $touches),
        ];

        return MarketStateReading::fromFit(MarketState::RangeBound, StateDirection::None, $fit, $evidence);
    }

    public function state(): MarketState
    {
        return MarketState::RangeBound;
    }
}
