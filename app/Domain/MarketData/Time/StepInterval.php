<?php

namespace App\Domain\MarketData\Time;

/**
 * How far one cursor step moves.
 *
 * Only the two granularities the product actually needs. A minute is pure UTC arithmetic and needs
 * no calendar; a day is a TRADING day and cannot be answered without one — see CalendarStepper for
 * why that asymmetry is deliberate rather than an omission.
 */
enum StepInterval: string
{
    case Minute = 'minute';
    case Day = 'day';

    /** A day step is only meaningful against the observed trading calendar. */
    public function needsCalendar(): bool
    {
        return $this === self::Day;
    }
}
