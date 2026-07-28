<?php

namespace App\Domain\MarketData\DTOs;

/**
 * A resolved cash/index spot level plus the provider that supplied it. The provenance half is the
 * point: it is persisted as `option_chain_captures.spot_source`, so "which provider actually
 * answered, per capture" is a query rather than a log-scrape (the metrics half of the
 * provider-independent-facts architecture, 2026-07-28).
 */
final readonly class SpotReference
{
    public function __construct(
        public float $value,
        public string $provider,
    ) {}
}
