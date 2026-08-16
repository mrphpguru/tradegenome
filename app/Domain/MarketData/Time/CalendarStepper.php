<?php

namespace App\Domain\MarketData\Time;

use App\Domain\MarketData\Identity\Services\TradingCalendar;
use App\Domain\MarketData\Time\Exceptions\CalendarCoverageException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Moves a UTC cursor by whole steps.
 *
 * The two granularities are deliberately asymmetric:
 *
 *   MINUTE  pure UTC arithmetic. A minute is a minute in every venue, so no calendar is consulted
 *           and stepping works for any instant, including one the calendar has never observed.
 *
 *   DAY     a TRADING day, resolved from the observed calendar. `cursor + 24h` is not a day step:
 *           applied on a Friday it lands on Saturday, and every read taken there returns nothing
 *           while looking perfectly valid. When the calendar cannot answer, this throws rather
 *           than approximating — an approximate cursor is a wrong answer that does not announce
 *           itself.
 *
 * Calendar logic itself lives in TradingCalendar; this class only walks it.
 */
final class CalendarStepper
{
    /** How far to search for the next observed trading day before declaring no coverage. */
    private const SEARCH_DAYS = 30;

    public function __construct(private readonly TradingCalendar $calendar) {}

    /**
     * @param  int  $steps  positive = forward, negative = backward
     */
    public function step(CarbonImmutable $cursor, StepInterval $interval, int $steps, string $universe): CarbonImmutable
    {
        $cursor = $cursor->utc();

        if ($steps === 0) {
            return $cursor;
        }

        return match ($interval) {
            StepInterval::Minute => $cursor->addMinutes($steps),
            StepInterval::Day => $this->stepTradingDays($cursor, $steps, $universe),
        };
    }

    /**
     * Walk N observed trading days, preserving the cursor's time of day.
     *
     * Time-of-day is preserved rather than reset to the session open because a research cursor at
     * 09:47 stepped a day forward means 09:47 the next session — resetting it would silently move
     * the user somewhere they did not ask to be.
     */
    private function stepTradingDays(CarbonImmutable $cursor, int $steps, string $universe): CarbonImmutable
    {
        $segmentId = $this->segmentIdFor($universe);
        $forward = $steps > 0;
        $wanted = abs($steps);

        // Deliberately tradingDays() rather than isTradingDay(). The latter falls back to a
        // weekday guess beyond the calendar's observed range — correct for its own purpose (gap
        // detection can reasonably assume an un-bootstrapped Tuesday was a session) but wrong
        // here, where a guessed cursor silently becomes the instant every downstream read is
        // taken at. tradingDays() returns only OBSERVED sessions, so running out of them is
        // visible as an empty list instead of an invented date.
        $days = $forward
            ? $this->calendar->tradingDays($segmentId, $cursor->addDay()->startOfDay(), $cursor->addDays(self::SEARCH_DAYS))
            : $this->calendar->tradingDays($segmentId, $cursor->subDays(self::SEARCH_DAYS), $cursor->subDay()->endOfDay());

        sort($days);

        if (! $forward) {
            $days = array_reverse($days);
        }

        if (count($days) < $wanted) {
            throw CalendarCoverageException::noCoverage($universe, $cursor->toDateString());
        }

        // Preserve time of day: a cursor at 09:47 stepped a day forward means 09:47 the next
        // session. Resetting to the open would move the user somewhere they did not ask to be.
        return CarbonImmutable::parse($days[$wanted - 1].' '.$cursor->format('H:i:s'), 'UTC');
    }

    private function segmentIdFor(string $universe): int
    {
        $id = DB::table('exchange_segments')->where('code', $universe)->value('id');

        return $id !== null
            ? (int) $id
            : throw CalendarCoverageException::unknownUniverse($universe);
    }
}
