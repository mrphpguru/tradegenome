<?php

namespace App\Domain\MarketData\DTOs;

/**
 * The futures curve for an instrument — spot plus every upcoming contract (front month
 * first), each carrying its basis to spot. Powers the cockpit's "all futures" panel.
 *
 * @param array<int, FuturesContractQuote> $contracts
 */
final readonly class FuturesCurve
{
    /** @param array<int, FuturesContractQuote> $contracts */
    public function __construct(
        public string $symbol,
        public ?float $spot,
        public array $contracts,
    ) {}
}
