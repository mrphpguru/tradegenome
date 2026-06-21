<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

/**
 * LE-1 · descriptive position-in-the-liquidity-field (LE-1 §9). `balance` is pure
 * geometry — 0 = at the below-barrier, 1 = at the above-barrier — banded into a factual
 * label ("Closer to support", "Balanced between liquidity pools"). No judgment.
 */
final readonly class MarketContext
{
    public function __construct(
        public string $label,
        public float $balance,   // 0..1 position between the two barriers
    ) {}
}
