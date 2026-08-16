<?php

namespace App\Domain\MarketData\Provider\Limits;

/**
 * WHERE a declared limit came from — carried alongside every value because a number nobody has
 * verified must never be mistaken for one the vendor published.
 *
 * The distinction is operational, not bookkeeping: a router may spend a `VendorDocumented` budget
 * to its stated edge, should hold back from an `Observed` one (we found the wall, not the spec),
 * and must treat `Unknown` as "no budget information", never as "unlimited".
 */
enum LimitSource: string
{
    /** Published by the provider in its own API documentation. */
    case VendorDocumented = 'vendor_documented';

    /** Recorded in this repo's own docs/config from prior work, not re-checked against the vendor. */
    case InternalDocumented = 'internal_documented';

    /** Derived from this platform's measured behaviour against the live API. */
    case Observed = 'observed';

    /** A working figure chosen without evidence. Treat as a guess, because it is one. */
    case Assumed = 'assumed';

    /** Genuinely not established. NOT the same as unlimited. */
    case Unknown = 'unknown';

    /** Whether the value may be relied on when calculating spend against a budget. */
    public function isTrustworthy(): bool
    {
        return $this === self::VendorDocumented || $this === self::Observed;
    }
}
