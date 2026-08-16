<?php

namespace App\Domain\MarketData\Provider\Health;

/**
 * Four states, deliberately. An operator acts on "is this working?", and a richer scale invites
 * argument about the boundaries instead of attention to the outage.
 */
enum ProviderHealthState: string
{
    /** Serving, with no recent refusals or failures. */
    case Healthy = 'HEALTHY';

    /** Still serving, but refusing or failing some requests — usually rate limits. */
    case Degraded = 'DEGRADED';

    /** Cannot serve: reports itself unusable, or every recent attempt failed. */
    case Unavailable = 'UNAVAILABLE';

    /** No evidence either way. NOT a synonym for healthy. */
    case Unknown = 'UNKNOWN';

    public function tone(): string
    {
        return match ($this) {
            self::Healthy => 'emerald',
            self::Degraded => 'amber',
            self::Unavailable => 'rose',
            self::Unknown => 'slate',
        };
    }
}
