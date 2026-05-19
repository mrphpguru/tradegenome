<?php

namespace App\Domain\Analytics\Support;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Strategy\Models\StrategyVersion;
use Carbon\CarbonImmutable;

/**
 * Builds canonical Period value objects anchored in the user's timezone.
 *
 * Every helper returns a half-open window [start, end). The DB stores
 * UTC; period boundaries are constructed in the trader's local timezone
 * so calendar buckets (today, this week, this month) line up with their
 * actual trading day rather than the server's clock.
 */
final class PeriodFactory
{
    public function today(string $timezone, ?CarbonImmutable $reference = null): Period
    {
        $now   = ($reference ?? CarbonImmutable::now())->setTimezone($timezone);
        $start = $now->startOfDay();
        $end   = $start->addDay();

        return new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Day,
            label:       $start->format('M j, Y'),
        );
    }

    public function thisWeek(string $timezone, ?CarbonImmutable $reference = null): Period
    {
        $now   = ($reference ?? CarbonImmutable::now())->setTimezone($timezone);
        $start = $now->startOfWeek();
        $end   = $start->addWeek();

        return new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Week,
            label:       'Week of '.$start->format('M j'),
        );
    }

    public function thisMonth(string $timezone, ?CarbonImmutable $reference = null): Period
    {
        $now   = ($reference ?? CarbonImmutable::now())->setTimezone($timezone);
        $start = $now->startOfMonth();
        $end   = $start->addMonth();

        return new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Month,
            label:       $start->format('F Y'),
        );
    }

    public function thisQuarter(string $timezone, ?CarbonImmutable $reference = null): Period
    {
        $now   = ($reference ?? CarbonImmutable::now())->setTimezone($timezone);
        $start = $now->startOfQuarter();
        $end   = $start->addQuarter();

        return new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Quarter,
            label:       'Q'.$start->quarter.' '.$start->year,
        );
    }

    /**
     * Rolling window: the last N full days ending at the next midnight
     * boundary. lastNDays(7) on a Tuesday at 15:00 returns the window
     * [Tue 00:00 - 7d, Wed 00:00) — 7 complete days.
     */
    public function lastNDays(int $days, string $timezone, ?CarbonImmutable $reference = null): Period
    {
        $now   = ($reference ?? CarbonImmutable::now())->setTimezone($timezone);
        $end   = $now->startOfDay()->addDay();
        $start = $end->subDays($days);

        return new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Custom,
            label:       "Last {$days} days",
        );
    }

    public function customRange(CarbonImmutable $start, CarbonImmutable $end, string $label): Period
    {
        return new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Custom,
            label:       $label,
        );
    }

    /**
     * The active window of a strategy version. Ends when the *next*
     * version became effective, or at $endIfActive (typically now()) if
     * this is the latest version.
     */
    public function forStrategyVersion(
        StrategyVersion $version,
        ?StrategyVersion $nextVersion,
        CarbonImmutable $endIfActive,
    ): Period {
        $start = CarbonImmutable::instance($version->effective_from ?? $version->created_at);
        $end   = $nextVersion?->effective_from !== null
            ? CarbonImmutable::instance($nextVersion->effective_from)
            : $endIfActive;

        return new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Version,
            label:       'v'.$version->version_number,
        );
    }
}
