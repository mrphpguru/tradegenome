<?php

namespace App\Domain\Execution\DTOs;

/**
 * The market structure stamped onto an execution at its entry moment (MSC Phase 1).
 * The archetype label is version-bound (entryArchetypeVersion); the levels are raw,
 * version-independent facts re-derivable from the immutable capture. Returned by
 * StampEntryStructureAction for CLI/diagnostic surfacing — not persisted as-is.
 */
final readonly class EntryStructureStamp
{
    public function __construct(
        public string $archetype,
        public string $archetypeVersion,
        public ?float $support,
        public ?float $resistance,
        public ?float $clarity,
        public ?int $dte,
        public int $captureId,
    ) {}
}
