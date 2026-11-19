<?php

namespace App\Domain\Account\DTOs;

/** One market's share of an account's trading, from the broker's breakdown. */
final readonly class MarketSplit
{
    public function __construct(
        public string $market,      // XAU, NATGAS, ...
        public string $pnl,
        public string $fees,        // negative
        public string $funding,
        public string $net,
        public int $fills,
        public int $liquidations,
    ) {}
}
