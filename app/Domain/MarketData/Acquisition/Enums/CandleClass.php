<?php

namespace App\Domain\MarketData\Acquisition\Enums;

/**
 * How a legacy `market_candles` series may be migrated onto canonical `instrument_bars`.
 *
 * The taxonomy exists because the legacy table stores an instrument NAME and the label
 * `'front'`, not an instrument identity. Migrating a row therefore means deciding WHICH real
 * contract it was about — and for some series that question has no safe answer, so the honest
 * outcome is to leave them where they are rather than invent an attribution.
 */
enum CandleClass: string
{
    /** Canonical identity already exists; migration is a lookup. */
    case Resolved = 'A';

    /** Facts exist but no canonical identity did — identity is registered first (Reason-B). */
    case IdentityRegistered = 'B';

    /** `'front'` commodity series that MAY be attributable, but only if the verification gate passes. */
    case GateRequired = 'C';

    /** Attribution is unavailable or was declined. Stays in `market_candles`, unmigrated. */
    case Frozen = 'D';

    public function migratesAutomatically(): bool
    {
        return $this === self::Resolved || $this === self::IdentityRegistered;
    }

    public function label(): string
    {
        return match ($this) {
            self::Resolved => 'A · identity resolved',
            self::IdentityRegistered => 'B · identity registered (Reason-B)',
            self::GateRequired => 'C · verification gate required',
            self::Frozen => 'D · frozen, not migrated',
        };
    }
}
