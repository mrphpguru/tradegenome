<?php

namespace App\Domain\Analytics\DTOs;

use Carbon\CarbonImmutable;

/**
 * Result of AnalyticsService::portfolioCalendarMonth().
 *
 * `days` is keyed by Y-m-d in the user's timezone for O(1) cell
 * lookup from the view. Empty days are NOT pre-populated — callers
 * iterate the calendar grid in user TZ and fall back to
 * CalendarDay::empty($date) for missing keys.
 *
 * `monthlyPnl` / `monthlyExecutionCount` are projections over the
 * same map; they exist so the header doesn't recompute them in
 * Blade.
 */
final readonly class CalendarMonthResult
{
    /**
     * @param array<string, CalendarDay> $days  Y-m-d (user TZ) → CalendarDay
     */
    public function __construct(
        public Period $period,
        public Scope $scope,
        public CarbonImmutable $dataAsOf,
        public array $days,
        public string $monthlyPnl,
        public int $monthlyExecutionCount,
        public bool $hasAnyReviewGap,
    ) {
    }

    public function day(string $date): ?CalendarDay
    {
        return $this->days[$date] ?? null;
    }
}
