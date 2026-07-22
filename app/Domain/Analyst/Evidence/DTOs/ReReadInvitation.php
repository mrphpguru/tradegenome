<?php

namespace App\Domain\Analyst\Evidence\DTOs;

use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use Carbon\CarbonImmutable;

/**
 * "You read 24,900 at 2:12 — worth another look."
 *
 * Carries the subject and when he last read it, and DELIBERATELY NOTHING ELSE. No delta, no reason,
 * no changed-kind list. The product law — state the staleness, never the change — is enforced by the
 * shape of this object rather than by renderer discipline: the renderer cannot leak what it was
 * never handed.
 *
 * Do not add fields here. If a consumer legitimately needs the what (AI Review, post-hoc), it asks
 * EvidenceComparator directly.
 */
final readonly class ReReadInvitation
{
    public function __construct(
        public EvidenceSubject $subject,
        public CarbonImmutable $readAt,
    ) {}
}
