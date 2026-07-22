<?php

namespace App\Domain\Analyst\Evidence\Contracts;

use App\Domain\Analyst\Evidence\DTOs\EvidenceRead;
use App\Domain\Analyst\Evidence\DTOs\EvidenceSnapshot;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use Carbon\CarbonImmutable;

/**
 * The reading memory. Append-only — no update, no delete.
 *
 * Journal consumes it to show what he knew when he decided; AI Coach consumes readings paired with
 * outcomes, which is not "was he right" but "what was on the table when he chose".
 */
interface EvidenceReadLog
{
    public function record(int $userId, EvidenceSnapshot $snapshot, CarbonImmutable $readAt): EvidenceRead;

    public function latestFor(int $userId, EvidenceSubject $subject): ?EvidenceRead;

    /** @return list<EvidenceRead> most recent first */
    public function readingsIn(int $userId, CarbonImmutable $from, CarbonImmutable $to): array;

    /** Distinct subjects the user has read within a window — the set staleness is evaluated over. */
    public function subjectsReadIn(int $userId, CarbonImmutable $from, CarbonImmutable $to): array;
}
