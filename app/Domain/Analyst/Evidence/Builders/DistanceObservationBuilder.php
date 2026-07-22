<?php

namespace App\Domain\Analyst\Evidence\Builders;

use App\Domain\Analyst\Evidence\Contracts\ObservationBuilder;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\DistanceObservation;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;

final class DistanceObservationBuilder implements ObservationBuilder
{
    /** Below this share of the session captured, today's range is too thin to be a yardstick. */
    private const MIN_COMPLETENESS = 0.60;

    public function kind(): ObservationKind
    {
        return ObservationKind::Distance;
    }

    public function build(EvidenceContext $context): EvidenceObservation
    {
        $window = $context->window;
        $provenance = new Provenance(
            asOf: $context->asOf,
            windowFrom: $window->spotSeries[0]['at'] ?? null,
            windowTo: $context->asOf,
            completeness: $window->completeness,
            source: 'option_chain_captures.future_ref',
        );

        $spot = $window->spot();
        if ($spot === null) {
            return new DistanceObservation(ObservationState::Unknown, $provenance, unknownReason: 'no spot reference captured in this session');
        }

        $points = abs($context->subject->strike - $spot);
        $range = $window->todayRange();
        $ratio = ($range !== null && $range > 0) ? $points / $range : null;

        // "Today's range" is measured from captured minutes only, so a thin session yields a small
        // range and therefore an inflated multiple. That is a weaker reading, not a full one.
        $thin = $window->completeness->ratio() < self::MIN_COMPLETENESS;

        return new DistanceObservation(
            $ratio === null || $thin ? ObservationState::Partial : ObservationState::Known,
            $provenance,
            points: $points,
            todayRange: $range,
            ratio: $ratio,
        );
    }
}
