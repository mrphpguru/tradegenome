<?php

namespace App\Domain\MarketData\MarketServices;

/**
 * Which price series a symbol's derived facts describe.
 *
 * The index and the front-month future are different series — the future carries basis and steps
 * at every roll — so a swing detected on one is not the same fact as a swing detected on the other.
 * Declaring the basis is what stops those two from being compared as though they were.
 *
 * Deliberately only two cases. A third ("whichever has data") is the implicit fallback this enum
 * exists to prevent.
 */
enum PriceBasis: string
{
    /** The cash index / spot series. */
    case Index = 'index';

    /** The dated contract holding the front-month role at the as-of date. */
    case FrontMonthFuture = 'front_month_future';

    /** Does resolving this basis depend on WHEN it is asked? */
    public function isAsOfDependent(): bool
    {
        return $this === self::FrontMonthFuture;
    }

    public function label(): string
    {
        return match ($this) {
            self::Index => 'INDEX',
            self::FrontMonthFuture => 'FRONT_MONTH_FUTURE',
        };
    }
}
