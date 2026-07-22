<?php

namespace App\Domain\MarketData\Evidence\DTOs;

/**
 * The Evidence card's read model — the six fields the Market Detail spec reserves.
 *
 * Evidence is an AGGREGATION, not a detector: every value is a restatement of something Price
 * Structure, Option Structure or the Liquidity Engine already produced. Nothing here computes a
 * market primitive, and nothing predicts.
 */
final readonly class MarketEvidenceRead
{
    public function __construct(
        public ?string $buyers,
        public ?string $sellers,
        public ?string $structure,
        public ?string $options,
        public ?string $volatility,
        public ?string $confidence,
        public ?string $expiry,   // the option contract the derivatives evidence is drawn from
        public ?string $asOf,
        public bool $hasData,
    ) {}

    public static function empty(): self
    {
        return new self(null, null, null, null, null, null, null, null, false);
    }
}
