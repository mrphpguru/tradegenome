<?php

namespace App\Domain\MarketData\Ingestion\Contracts;

use Carbon\CarbonImmutable;

/**
 * The single authority on whether a timestamp is inside a legitimate trading session for an exchange
 * (Market Data v1 §5B). The full Market Session Manager (PREOPEN/OPEN/CLOSED/HOLIDAY/HALFDAY/MUHURAT,
 * calendar-backed) implements this; the Data Integrity Validator depends only on this narrow contract
 * so it can reject impossible timestamps without owning session logic.
 */
interface SessionAuthority
{
    /** True if `$ts` falls within a real session window for `$exchange` on that date. */
    public function isWithinSession(string $exchange, CarbonImmutable $ts): bool;
}
