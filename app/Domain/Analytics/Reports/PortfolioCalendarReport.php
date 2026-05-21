<?php

namespace App\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\CalendarDay;
use App\Domain\Analytics\DTOs\CalendarMonthResult;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Queries\DailyRollupsInMonth;
use Carbon\CarbonImmutable;

/**
 * Thin assembler for the Portfolio Calendar (CAL-1A) month view.
 *
 * The whole report is descriptive sums + counts — no statistical
 * patterns, no cohort math. The work happens in the query; this
 * class just packages it into the result DTO and computes the
 * monthly projection.
 *
 * The calendar surface itself enforces the read-only / no-snapshot
 * invariants of the analytics layer. This class adds no caching,
 * no event firing, no mutation.
 */
final class PortfolioCalendarReport
{
    public function __construct(
        private readonly DailyRollupsInMonth $query,
    ) {
    }

    public function build(Period $period, Scope $scope, string $timezone): CalendarMonthResult
    {
        $days = $this->query->run($period, $scope, $timezone);

        $monthlyPnl = '0';
        $monthlyCount = 0;
        $anyReviewGap = false;

        foreach ($days as $day) {
            $monthlyPnl = bcadd($monthlyPnl, $day->dayPnl, 2);
            $monthlyCount += $day->executionCount;
            if ($day->hasReviewGap) {
                $anyReviewGap = true;
            }
        }

        return new CalendarMonthResult(
            period:                $period,
            scope:                 $scope,
            dataAsOf:              CarbonImmutable::now(),
            days:                  $days,
            monthlyPnl:            $monthlyPnl,
            monthlyExecutionCount: $monthlyCount,
            hasAnyReviewGap:       $anyReviewGap,
        );
    }

    /**
     * Project a CalendarMonthResult into weekly totals. Weeks are
     * computed in PHP from the day map; no second SQL hit.
     *
     * @return array<int, array{
     *     start: string,
     *     end: string,
     *     label: string,
     *     pnl: string,
     *     executionCount: int,
     *     days: array<int, CalendarDay>
     * }>
     */
    /**
     * Default $weekStartDayOfWeek is 7 (Sunday, ISO) — matches the
     * Sun → Sat layout the calendar surface ships with. Pass 1
     * (Monday) for ISO-week aggregation if a future caller needs it.
     */
    public function weeklyProjection(CalendarMonthResult $result, string $timezone, int $weekStartDayOfWeek = 7): array
    {
        $start = $result->period->start->setTimezone($timezone)->startOfDay();
        $end   = $result->period->end->setTimezone($timezone)->startOfDay();

        // Snap to the week start ON OR BEFORE the period start.
        $cursor = $start;
        while ((int) $cursor->dayOfWeekIso !== $weekStartDayOfWeek) {
            $cursor = $cursor->subDay();
        }

        $weeks = [];
        while ($cursor->lt($end)) {
            $weekEnd = $cursor->addDays(7);

            $weekDays = [];
            $weekPnl = '0';
            $weekCount = 0;
            for ($i = 0; $i < 7; $i++) {
                $dayDate = $cursor->addDays($i);
                $key = $dayDate->format('Y-m-d');
                $day = $result->day($key) ?? CalendarDay::empty($key);
                $weekDays[] = $day;
                if ($day->hasActivity()) {
                    $weekPnl = bcadd($weekPnl, $day->dayPnl, 2);
                    $weekCount += $day->executionCount;
                }
            }

            $weeks[] = [
                'start'          => $cursor->format('Y-m-d'),
                'end'            => $weekEnd->subDay()->format('Y-m-d'),
                'label'          => $cursor->format('M j').' – '.$weekEnd->subDay()->format('M j'),
                'pnl'            => $weekPnl,
                'executionCount' => $weekCount,
                'days'           => $weekDays,
            ];

            $cursor = $weekEnd;
        }

        return $weeks;
    }
}
