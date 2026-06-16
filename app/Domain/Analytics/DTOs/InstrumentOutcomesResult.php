<?php

namespace App\Domain\Analytics\DTOs;

/**
 * Closed-execution outcomes for one instrument over a period, as lightweight rows
 * (not Eloquent models). Consumed by MK-1's MarketMatchService, which buckets the
 * rows by the current market regime. One-sided and descriptive — no interpretation.
 */
final readonly class InstrumentOutcomesResult
{
    /** @param array<int, InstrumentOutcomeRow> $rows */
    public function __construct(
        public Period $period,
        public Scope $scope,
        public array $rows,
    ) {}

    public function sampleSize(): int
    {
        return count($this->rows);
    }
}
