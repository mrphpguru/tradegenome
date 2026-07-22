<?php

namespace App\Domain\Analyst\Evidence\Builders;

use App\Domain\Analyst\Evidence\Contracts\ObservationBuilder;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\DefendersObservation;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;
use App\Domain\Analyst\Evidence\Support\ChainReader;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;

final class DefendersObservationBuilder implements ObservationBuilder
{
    public function kind(): ObservationKind
    {
        return ObservationKind::Defenders;
    }

    public function build(EvidenceContext $context): EvidenceObservation
    {
        $window = $context->window;
        $provenance = new Provenance(
            asOf: $context->asOf,
            windowFrom: $window->referenceAt,
            windowTo: $context->asOf,
            completeness: $window->completeness,
            source: 'option_chain_strikes (OI change)',
        );

        $walls = ChainReader::wallsBetween($context);
        $nearest = $walls[0] ?? null;

        if ($nearest === null) {
            return new DefendersObservation(ObservationState::Unknown, $provenance, unknownReason: 'no wall between spot and strike to watch');
        }

        $field = $context->subject->isCall() ? 'ce_oi' : 'pe_oi';
        $key = $window->strikeKey($nearest['strike']);
        $then = (int) ($window->strikesThen[$key][$field] ?? 0);
        $now = (int) $nearest['oi'];

        if ($then <= 0) {
            return new DefendersObservation(
                ObservationState::Partial,
                $provenance,
                strike: $nearest['strike'],
                changePct: null,
                oiNow: $now,
                direction: 'unclear',
                sinceLabel: $window->referenceAt !== null ? $context->clockLabel($window->referenceAt) : null,
            );
        }

        $changePct = ($now - $then) / $then * 100;

        $direction = match (true) {
            $changePct >= DefendersObservation::MIN_CHANGE_PCT => 'adding',
            $changePct <= -DefendersObservation::MIN_CHANGE_PCT => 'reducing',
            default => 'unclear',
        };

        return new DefendersObservation(
            ObservationState::Known,
            $provenance,
            strike: $nearest['strike'],
            changePct: $changePct,
            oiNow: $now,
            direction: $direction,
            sinceLabel: $window->referenceAt !== null ? $context->clockLabel($window->referenceAt) : null,
        );
    }
}
