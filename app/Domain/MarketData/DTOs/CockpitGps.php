<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;

/**
 * MK-1 Market GPS — the plain-English market read (from the commentary engine) plus
 * the key levels for the ladder. Descriptive; the words come from the same engine that
 * already passes the forbidden-vocabulary guard. Nullable fields when the chain lacks
 * the inputs (e.g. no ATM straddle for max pain).
 */
final readonly class CockpitGps
{
    public function __construct(
        public string $headline,
        public string $summary,
        public ?float $price,
        public ?float $callWall,
        public ?float $putWall,
        public ?float $maxPain,
        public ?float $pcr,
        public CarbonImmutable $asOf,
    ) {}
}
