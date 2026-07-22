<?php

namespace App\Domain\Analyst\Evidence\Services;

use App\Domain\Analyst\Evidence\Contracts\EvidenceQuery;
use App\Domain\Analyst\Evidence\Contracts\EvidenceReadLog;
use App\Domain\Analyst\Evidence\Contracts\StalenessWatch;
use App\Domain\Analyst\Evidence\DTOs\EvidenceSnapshot;
use App\Domain\Analyst\Evidence\DTOs\ReReadInvitation;
use Carbon\CarbonImmutable;

/**
 * Produces the re-read invitation by comparison, not by scanning and not on a schedule.
 *
 * Three product properties fall out of this mechanism rather than being coded:
 *  · repeats are impossible — recording a new read moves the baseline, so the invitation is
 *    extinguished rather than filtered;
 *  · time-only staleness works — the Time signature buckets minutes remaining, so a reading can go
 *    stale with nothing in the chain having moved;
 *  · Known → Unknown is material — a capture gap invites a re-read, because his reading is now
 *    thinner than he believes.
 */
final class StalenessEvaluator implements StalenessWatch
{
    public function __construct(
        private readonly EvidenceReadLog $readLog,
        private readonly EvidenceQuery $evidence,
        private readonly EvidenceComparator $comparator,
    ) {}

    public function invitationFor(int $userId, CarbonImmutable $asOf): ?ReReadInvitation
    {
        $sessionStart = $asOf->setTimezone('Asia/Kolkata')->startOfDay()->setTimezone($asOf->timezone);

        $best = null;
        $bestMagnitude = 0;

        foreach ($this->readLog->subjectsReadIn($userId, $sessionStart, $asOf) as $subject) {
            $read = $this->readLog->latestFor($userId, $subject);
            if ($read === null) {
                continue;
            }

            $baseline = $this->baselineFor($read->snapshot);
            if ($baseline === null) {
                continue;   // cannot compare honestly across versions — suppress rather than guess
            }

            $current = $this->evidence->for($subject, $asOf);
            $delta = $this->comparator->compare($baseline, $current);

            if ($delta->isMaterial() && $delta->magnitude > $bestMagnitude) {
                $bestMagnitude = $delta->magnitude;
                $best = new ReReadInvitation($subject, $read->readAt);
            }
        }

        return $best;
    }

    /**
     * A read stored under an older evidenceVersion is re-derived at its ORIGINAL asOf under the
     * current builders, so the comparison stays apples-to-apples. That re-derivation is only
     * possible because the compiler is pure and time-parameterised.
     *
     * signatureVersion needs no handling here: restoring a snapshot rebuilds observations from
     * their facts, so they are re-signed under the current definitions automatically.
     */
    private function baselineFor(EvidenceSnapshot $stored): ?EvidenceSnapshot
    {
        if ($stored->evidenceVersion === EvidenceCompiler::EVIDENCE_VERSION) {
            return $stored;
        }

        $rederived = $this->evidence->for($stored->subject, $stored->asOf);

        return $rederived->observations === [] ? null : $rederived;
    }
}
