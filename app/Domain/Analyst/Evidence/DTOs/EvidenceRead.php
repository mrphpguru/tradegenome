<?php

namespace App\Domain\Analyst\Evidence\DTOs;

use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use Carbon\CarbonImmutable;

/**
 * The memory — what the trader actually saw, and when. The only user-scoped state in the platform,
 * and append-only: a reading is never updated or deleted.
 *
 * The snapshot is stored verbatim rather than as a pointer, because warehouse backfill can change
 * history underneath a re-derivation and a builder change would otherwise silently rewrite what the
 * trader was shown.
 */
final readonly class EvidenceRead
{
    public function __construct(
        public int $userId,
        public EvidenceSubject $subject,
        public EvidenceSnapshot $snapshot,
        public CarbonImmutable $readAt,
        public ?int $id = null,
    ) {}
}
