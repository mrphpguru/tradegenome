<?php

namespace App\Domain\Analyst\Evidence\Builders;

use App\Domain\Analyst\Evidence\Contracts\ObservationBuilder;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;
use App\Domain\Analyst\Evidence\Observations\StructureObservation;
use App\Domain\Analyst\Evidence\Support\ChainReader;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;

final class StructureObservationBuilder implements ObservationBuilder
{
    public function kind(): ObservationKind
    {
        return ObservationKind::Structure;
    }

    public function build(EvidenceContext $context): EvidenceObservation
    {
        $window = $context->window;
        $provenance = new Provenance(
            asOf: $context->asOf,
            windowFrom: $context->asOf,
            windowTo: $context->asOf,
            completeness: $window->completeness,
            source: 'option_chain_strikes',
        );

        if (! $window->hasChain() || $window->spot() === null) {
            return new StructureObservation(ObservationState::Unknown, $provenance, unknownReason: 'no chain captured at or before this moment');
        }

        return new StructureObservation(
            ObservationState::Known,
            $provenance,
            walls: ChainReader::wallsBetween($context),
            side: $context->subject->isCall() ? 'call' : 'put',
        );
    }
}
