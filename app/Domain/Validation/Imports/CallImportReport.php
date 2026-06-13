<?php

namespace App\Domain\Validation\Imports;

/**
 * Summary of a CSV call import (Validation context). Counts + per-row reasons for the
 * invalid rows, and whether it was a dry run (nothing written).
 */
final readonly class CallImportReport
{
    /** @param array<int, array{row: int, reason: string}> $invalid */
    public function __construct(
        public int $imported,
        public int $skippedDuplicates,
        public array $invalid,
        public int $createdInfluencers,
        public bool $dryRun,
    ) {}

    public function invalidCount(): int
    {
        return count($this->invalid);
    }
}
