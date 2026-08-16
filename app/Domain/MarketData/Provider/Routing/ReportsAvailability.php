<?php

namespace App\Domain\MarketData\Provider\Routing;

/**
 * OPTIONAL for an adapter. Implement it when a source can meaningfully answer "am I usable right
 * now?" — a broker whose session may have lapsed, a vendor whose key may be missing.
 *
 * Deliberately not part of the acquisition port. Most sources cannot answer cheaply, and forcing
 * every adapter to invent an answer would turn "I don't know" into a fabricated "yes". An adapter
 * that does not implement this is treated as available and simply fails at fetch if it is not —
 * which is the honest default, since being refused is evidence and guessing is not.
 */
interface ReportsAvailability
{
    /**
     * False only on positive evidence of being unusable (no token, dead session). Uncertainty must
     * answer true and let the request decide, rather than removing a working provider on a hunch.
     */
    public function isAvailable(): bool;
}
