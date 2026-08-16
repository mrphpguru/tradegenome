<?php

namespace App\Domain\MarketData\Time\Exceptions;

use RuntimeException;

/**
 * Thrown when a trading-day step is asked for beyond what the observed calendar can answer.
 *
 * The calendar is built from observed sessions, so it has a real end. Stepping past that edge could
 * only be done by guessing (cursor + 24h), which would land on a Saturday and quietly corrupt every
 * downstream read. Failing here is the honest answer; the fix is to extend calendar coverage.
 */
final class CalendarCoverageException extends RuntimeException
{
    public static function noCoverage(string $universe, string $fromDate): self
    {
        return new self(
            "The observed trading calendar cannot answer a day step for universe '{$universe}' from "
            ."{$fromDate}. Extend calendar coverage (TradingCalendarBootstrapper) for that segment "
            .'and date range. A day step is never approximated as +24h — that lands on non-trading '
            .'days and silently corrupts every read taken at the resulting cursor.'
        );
    }

    public static function unknownUniverse(string $universe): self
    {
        return new self(
            "Unknown market universe '{$universe}': no exchange_segments row has that code. A day "
            .'step needs a segment to read the trading calendar for.'
        );
    }
}
