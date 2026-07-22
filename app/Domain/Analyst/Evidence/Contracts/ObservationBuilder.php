<?php

namespace App\Domain\Analyst\Evidence\Contracts;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;

/**
 * One per kind. Owns fetching its own evidence from the context, deciding Known/Partial/Unknown,
 * phrasing its statement and computing its signature.
 *
 * Must never: access a clock, know about other kinds, know a consumer exists, or know what a line
 * is. Named ObservationBuilder rather than Observer to avoid collision with Laravel model observers.
 */
interface ObservationBuilder
{
    public function kind(): ObservationKind;

    public function build(EvidenceContext $context): EvidenceObservation;
}
