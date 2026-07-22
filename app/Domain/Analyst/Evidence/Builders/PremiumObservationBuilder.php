<?php

namespace App\Domain\Analyst\Evidence\Builders;

use App\Domain\Analyst\Evidence\Contracts\ObservationBuilder;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;
use App\Domain\Analyst\Evidence\Observations\PremiumObservation;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;

final class PremiumObservationBuilder implements ObservationBuilder
{
    public function kind(): ObservationKind
    {
        return ObservationKind::Premium;
    }

    public function build(EvidenceContext $context): EvidenceObservation
    {
        $window = $context->window;
        $provenance = new Provenance(
            asOf: $context->asOf,
            windowFrom: $window->referenceAt,
            windowTo: $context->asOf,
            completeness: $window->completeness,
            source: 'option_chain_strikes (ltp)',
        );

        $field = $context->subject->isCall() ? 'ce_ltp' : 'pe_ltp';
        $key = $window->strikeKey($context->subject->strike);

        $now = $window->strikesNow[$key][$field] ?? null;
        if ($now === null) {
            return new PremiumObservation(ObservationState::Unknown, $provenance, unknownReason: 'no premium captured for this strike');
        }

        $then = $window->strikesThen[$key][$field] ?? null;

        return new PremiumObservation(
            $then === null ? ObservationState::Partial : ObservationState::Known,
            $provenance,
            now: (float) $now,
            then: $then !== null ? (float) $then : null,
            sinceLabel: $window->referenceAt !== null ? $context->clockLabel($window->referenceAt) : null,
        );
    }
}
