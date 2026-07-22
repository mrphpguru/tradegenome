<?php

namespace App\Domain\Analyst\Evidence\Builders;

use App\Domain\Analyst\Evidence\Contracts\ObservationBuilder;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;
use App\Domain\Analyst\Evidence\Observations\TodaysBehaviourObservation;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;

final class TodaysBehaviourObservationBuilder implements ObservationBuilder
{
    /** Below this many sampled checkpoints the session hasn't shown enough behaviour to count. */
    private const MIN_CHECKPOINTS = 3;

    public function kind(): ObservationKind
    {
        return ObservationKind::TodaysBehaviour;
    }

    public function build(EvidenceContext $context): EvidenceObservation
    {
        $history = $context->window->wallHistory;

        $provenance = new Provenance(
            asOf: $context->asOf,
            windowFrom: $history[0]['at'] ?? null,
            windowTo: $context->asOf,
            completeness: $context->window->completeness,
            source: 'option_chain_strikes (wall leadership series)',
            sampleSize: count($history),
        );

        if (count($history) < self::MIN_CHECKPOINTS) {
            return new TodaysBehaviourObservation(ObservationState::Unknown, $provenance, unknownReason: 'not enough of this session captured yet');
        }

        $breaks = 0;
        $wallChanges = 0;

        for ($i = 1, $n = count($history); $i < $n; $i++) {
            $prev = $history[$i - 1];
            $curr = $history[$i];

            foreach (['call', 'put'] as $side) {
                if ($prev[$side] !== null && $curr[$side] !== null && $prev[$side] !== $curr[$side]) {
                    $wallChanges++;
                }
            }

            // A break is spot crossing the wall that stood on that side, in the direction that clears it.
            if ($prev['spot'] !== null && $curr['spot'] !== null) {
                if ($prev['call'] !== null && $curr['call'] !== null
                    && $prev['spot'] <= $prev['call'] && $curr['spot'] > $curr['call']) {
                    $breaks++;
                }
                if ($prev['put'] !== null && $curr['put'] !== null
                    && $prev['spot'] >= $prev['put'] && $curr['spot'] < $curr['put']) {
                    $breaks++;
                }
            }
        }

        return new TodaysBehaviourObservation(ObservationState::Known, $provenance, breaks: $breaks, wallChanges: $wallChanges);
    }
}
