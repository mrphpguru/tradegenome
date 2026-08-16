<?php

namespace App\Domain\MarketData\Provider\Routing;

/**
 * OPTIONAL, and separate from {@see ReportsAvailability} on purpose.
 *
 * Availability answers "should the router try you?", where uncertainty must answer YES — removing a
 * possibly-working source on a hunch is worse than spending a request to find out. That makes it
 * the wrong signal to DISPLAY: an adapter that could not reach its sidecar returns "available", and
 * showing that as "auth OK" states something nobody verified.
 *
 * This answers the reporting question instead, and is allowed to say UNKNOWN.
 */
interface ReportsAuthState
{
    /** 'OK' when confirmed authenticated, 'FAILED' when confirmed not, 'UNKNOWN' when unascertainable. */
    public function authState(): string;
}
