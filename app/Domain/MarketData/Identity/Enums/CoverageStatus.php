<?php

namespace App\Domain\MarketData\Identity\Enums;

/**
 * Why a configured symbol does or does not resolve to a canonical bar history.
 *
 * Four distinct answers, deliberately not collapsed into a boolean: "no data" and "the data is on
 * a different instrument" have opposite fixes — one is an acquisition job, the other an identity
 * job — and reporting both as "missing" is how the wrong one gets worked on.
 */
enum CoverageStatus: string
{
    /** No canonical instrument answers this symbol at all. */
    case IdentityMissing = 'identity_missing';

    /** The instrument resolves correctly, but no m1 bars have ever been acquired for it. */
    case NoBars = 'no_bars';

    /** Resolution lands on an instrument with no bars while a sibling under the same underlying has them. */
    case BarsOnOtherInstrument = 'bars_on_other_instrument';

    /** Resolves to an instrument that holds real m1 history. */
    case Resolved = 'resolved';

    public function isHealthy(): bool
    {
        return $this === self::Resolved;
    }

    public function label(): string
    {
        return match ($this) {
            self::IdentityMissing => 'IDENTITY MISSING',
            self::NoBars => 'NO BARS',
            self::BarsOnOtherInstrument => 'BARS ON OTHER INSTRUMENT',
            self::Resolved => 'RESOLVED',
        };
    }
}
