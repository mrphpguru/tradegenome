<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;

/**
 * One futures contract on the curve — its expiry, last price, and basis (premium /
 * discount) versus spot. `basis = price − spot`; positive is a premium (contango),
 * negative a discount (backwardation).
 */
final readonly class FuturesContractQuote
{
    public function __construct(
        public string $symbol,
        public CarbonImmutable $expiry,
        public ?float $price,
        public ?float $basis,
        public ?float $basisPct,
    ) {}

    public function isPremium(): bool
    {
        return $this->basis !== null && $this->basis > 0;
    }

    public function expiryLabel(): string
    {
        return $this->expiry->format('d M Y');
    }
}
