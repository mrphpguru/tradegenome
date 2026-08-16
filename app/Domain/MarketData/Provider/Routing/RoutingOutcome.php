<?php

namespace App\Domain\MarketData\Provider\Routing;

/**
 * What happened to one provider on one routing decision.
 *
 * Recorded per attempt so a fallback is never silent: "Fyers served this" is only half the story
 * if SmartAPI was rate-limited first, and a system that hides the first half will keep failing over
 * indefinitely while looking healthy.
 */
enum RoutingOutcome: string
{
    /** Served the request. */
    case Used = 'used';

    /** No adapter is registered for this provider key. */
    case NoAdapter = 'no_adapter';

    /** The provider does not support this capability at all. */
    case Unsupported = 'unsupported';

    /** Supported, but this provider holds no identifier for this instrument. */
    case NoMapping = 'no_mapping';

    /** Eligible on paper, but not authenticated or otherwise not answering right now. */
    case Unavailable = 'unavailable';

    /** Refused for rate/quota reasons — the provider is fine, we asked too fast. */
    case RateLimited = 'rate_limited';

    /** Any other failure while fetching. */
    case Failed = 'failed';

    /** True where the provider was never asked, as opposed to asked and unable. */
    public function isSkip(): bool
    {
        return in_array($this, [self::NoAdapter, self::Unsupported, self::NoMapping, self::Unavailable], true);
    }
}
