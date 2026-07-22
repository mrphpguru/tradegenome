<?php

namespace App\Domain\Analyst\Evidence\Services;

use App\Domain\Analyst\Evidence\DTOs\EvidenceSnapshot;
use App\Domain\Analyst\Evidence\DTOs\SnapshotDelta;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\ValueObjects\ReadingSignature;

/**
 * Compares SNAPSHOTS, never raw market events. Two snapshots differ materially iff their reading
 * signatures differ — there is deliberately no threshold here on premium, OI or distance.
 *
 * Reads no market data and knows nothing about users.
 */
final class EvidenceComparator
{
    public function compare(EvidenceSnapshot $before, EvidenceSnapshot $after): SnapshotDelta
    {
        if (! $before->subject->equals($after->subject)) {
            return SnapshotDelta::none();
        }

        $changed = [];
        $magnitude = 0;

        foreach (ObservationKind::cardOrder() as $kind) {
            $a = $before->observation($kind)?->signature() ?? ReadingSignature::unknown();
            $b = $after->observation($kind)?->signature() ?? ReadingSignature::unknown();

            if (! $a->equals($b)) {
                $changed[] = $kind;
                $magnitude += max(1, $b->distanceFrom($a));
            }
        }

        return new SnapshotDelta($changed, $magnitude);
    }
}
