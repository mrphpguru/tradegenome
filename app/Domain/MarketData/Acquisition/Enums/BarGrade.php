<?php

namespace App\Domain\MarketData\Acquisition\Enums;

/**
 * How a bar in `instrument_bars.grade` came to exist — its EVIDENCE KIND, not its quality.
 *
 * The numeric order is storage ordering only. It is NOT a quality ranking, and nothing may
 * sort, threshold or "prefer lower" on it: a Repaired direct historical observation is often
 * better market evidence than a Derived bar, because the first is a real print that was
 * corrected while the second was never observed at this granularity at all. That is why this
 * enum deliberately exposes no comparison operator — a caller that wants "is this a real
 * print?" must ask `isObserved()` and say so.
 *
 * Three facts about a bar are independent and stay in their own columns: WHO supplied it
 * (`provider`), WHICH correction of it this is (`revision`), and HOW it came to exist (here).
 * Collapsing any pair loses the ability to answer questions about the other.
 */
enum BarGrade: int
{
    /** Observed at this granularity from the venue-primary feed for this instrument. */
    case ObservedPrimary = 0;

    /** Observed at this granularity, but from a non-primary feed for this instrument. */
    case ObservedSecondary = 1;

    /** Never observed at this granularity — computed from finer bars (m1 → m15) or another series. */
    case Derived = 2;

    /** A direct observation that was subsequently corrected (gap fill, bad print, vendor restatement). */
    case Repaired = 3;

    /** True when the bar is a real print at this granularity, whatever its provider or revision. */
    public function isObserved(): bool
    {
        return $this === self::ObservedPrimary || $this === self::ObservedSecondary;
    }

    public function label(): string
    {
        return match ($this) {
            self::ObservedPrimary => 'Observed (primary)',
            self::ObservedSecondary => 'Observed (secondary)',
            self::Derived => 'Derived',
            self::Repaired => 'Repaired',
        };
    }
}
