<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

/**
 * The Liquidity card's read model — exactly the six fields the Market Detail spec reserves.
 * Every field is nullable: null means the engine could not read that, and the card renders its
 * placeholder rather than a fabricated value.
 */
final readonly class LiquidityCardRead
{
    public function __construct(
        public ?string $aboveLiquidity,
        public ?string $price,
        public ?string $belowLiquidity,
        public ?string $nearestPool,
        public ?string $distance,
        public ?string $strength,
        public ?string $asOf,
        public bool $hasData,
        public ?string $reason = null,
    ) {}

    public static function empty(?string $reason = null): self
    {
        return new self(null, null, null, null, null, null, null, false, $reason);
    }
}
