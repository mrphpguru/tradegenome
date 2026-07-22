<?php

namespace App\Domain\Analyst\Evidence\Card;

use App\Domain\Analyst\Evidence\DTOs\EvidenceSnapshot;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation as Obs;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;

/**
 * Arranges a snapshot's observations into the six ordered, labelled lines. Computes nothing.
 *
 * All six lines always render. A line that cannot be filled states so — a missing line reads as
 * "nothing to report there", which is exactly wrong on a day the feed is struggling.
 */
final class EvidenceCardComposer
{
    /** @return list<EvidenceLine> */
    public function compose(EvidenceSnapshot $snapshot): array
    {
        $lines = [];
        $position = 0;

        foreach (ObservationKind::cardOrder() as $kind) {
            $observation = $snapshot->observation($kind) ?? $this->missing($kind, $snapshot);

            $lines[] = new EvidenceLine($kind, $observation, $kind->label(), $position++);
        }

        return $lines;
    }

    /** A kind that produced nothing at all still occupies its line, stated as unknown. */
    private function missing(ObservationKind $kind, EvidenceSnapshot $snapshot): EvidenceObservation
    {
        $class = Obs::classFor($kind);

        return $class::fromFacts(
            ObservationState::Unknown,
            ['unknownReason' => 'not observed in this compilation'],
            new Provenance($snapshot->asOf, null, null, $snapshot->completeness, 'none'),
        );
    }
}
