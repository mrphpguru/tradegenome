<?php

namespace App\Domain\MarketData\Acquisition\DTOs;

/**
 * What a canonical bar write actually did, including what it REFUSED to do.
 *
 * Conflicts are returned rather than thrown so a long backfill reports every conflicting instant
 * in one pass instead of dying on the first. The caller decides whether to stop; the writer only
 * guarantees it never resolved a conflict on its own.
 */
final readonly class BarWriteResult
{
    /** @param list<BarConflict> $conflicts */
    public function __construct(
        public SyncCounts $counts,
        public array $conflicts = [],
        public int $skipped = 0,
        /** Bars corrected inside their finalization window, each with `revision` incremented. */
        public int $restated = 0,
    ) {}

    public function hasConflicts(): bool
    {
        return $this->conflicts !== [];
    }

    public function merge(self $other): self
    {
        return new self(
            $this->counts->plus($other->counts),
            array_merge($this->conflicts, $other->conflicts),
            $this->skipped + $other->skipped,
            $this->restated + $other->restated,
        );
    }

    public static function zero(): self
    {
        return new self(SyncCounts::zero());
    }
}
