<?php

namespace App\Domain\Analytics\DTOs;

/**
 * Single trading-day cell for the Portfolio Calendar (CAL-1A).
 *
 * Anchored on `closed_at` in the user's timezone — a trade planned
 * Mon, opened Tue, closed Wed appears under Wed. `date` is the
 * Y-m-d key in user TZ.
 *
 * `dayPnl` is a decimal string (bcmath-friendly), matching every
 * other analytics DTO. Renderers format it.
 */
final readonly class CalendarDay
{
    public function __construct(
        public string $date,
        public string $dayPnl,
        public int $executionCount,
        public int $groupCount,
        public int $distinctStrategyVersionCount,
        public int $journalCount,
        public bool $hasReviewGap,
    ) {
    }

    public static function empty(string $date): self
    {
        return new self(
            date:                         $date,
            dayPnl:                       '0',
            executionCount:               0,
            groupCount:                   0,
            distinctStrategyVersionCount: 0,
            journalCount:                 0,
            hasReviewGap:                 false,
        );
    }

    public function hasActivity(): bool
    {
        return $this->executionCount > 0;
    }

    /**
     * True when the day's executions form more than one "leg per trade idea" —
     * i.e. there is at least one multi-leg ExecutionGroup on this day.
     * Drives the "N trades · M legs" cell copy.
     */
    public function hasMultiLegStructures(): bool
    {
        return $this->executionCount > $this->groupCount;
    }
}
