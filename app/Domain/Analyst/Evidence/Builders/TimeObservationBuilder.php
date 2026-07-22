<?php

namespace App\Domain\Analyst\Evidence\Builders;

use App\Domain\Analyst\Evidence\Contracts\ObservationBuilder;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;
use App\Domain\Analyst\Evidence\Observations\TimeObservation;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;

final class TimeObservationBuilder implements ObservationBuilder
{
    public function kind(): ObservationKind
    {
        return ObservationKind::Time;
    }

    public function build(EvidenceContext $context): EvidenceObservation
    {
        $close = $context->window->sessionClose;

        $provenance = new Provenance(
            asOf: $context->asOf,
            windowFrom: $context->asOf,
            windowTo: $close,
            completeness: $context->window->completeness,
            source: 'market_session + prior expiry sessions',
            sampleSize: count($context->priorWindowTravel),
        );

        if ($close === null) {
            return new TimeObservation(ObservationState::Unknown, $provenance, unknownReason: 'session hours unavailable for this underlying');
        }

        $remaining = max(0, (int) round($context->asOf->diffInMinutes($close, false)));

        $travel = $context->priorWindowTravel;
        $sessions = count($travel);

        return new TimeObservation(
            $sessions >= TimeObservation::MIN_SESSIONS ? ObservationState::Known : ObservationState::Partial,
            $provenance,
            minutesRemaining: $remaining,
            windowLow: $travel === [] ? null : min($travel),
            windowHigh: $travel === [] ? null : max($travel),
            sessions: $sessions,
        );
    }
}
