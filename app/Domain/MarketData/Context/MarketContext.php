<?php

namespace App\Domain\MarketData\Context;

use Carbon\CarbonImmutable;

/**
 * The resolved market context every Market Detail read model shares for one request: which
 * instrument, which expiry, which session, as of when. It is produced only by
 * {@see MarketContextResolver} — read models never assemble one themselves, and never pick an
 * expiry on their own. See docs/market/MARKET_CONTEXT.md for the rule and why it exists (four
 * expiries are captured per cycle; letting each card choose independently made the cockpit, the
 * Liquidity card and the Option Structure card show different contracts on the same page).
 */
final readonly class MarketContext
{
    public function __construct(
        public string $instrument,   // resolved, upper-cased underlying
        public string $expiry,       // Y-m-d — the one expiry the whole page reads
        public string $tradeDate,    // Y-m-d, IST session date the context is anchored on
        public CarbonImmutable $asOf, // the moment the context was resolved as of
        // The ONE capture every chain-based card on the page reads: same id, same instant. Pinned
        // by the resolver (latest 'ok' capture of $expiry at/before $asOf, then any-status, then
        // earliest) so Header, Option Structure and Liquidity can never land on different rows. Null
        // only when the expiry has no capture at all — cards then show their placeholder.
        public ?int $captureId = null,
        public ?CarbonImmutable $capturedAt = null,
    ) {}
}
