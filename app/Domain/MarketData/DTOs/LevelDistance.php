<?php

namespace App\Domain\MarketData\DTOs;

/**
 * The nearest support/resistance strike relative to spot, with signed distance —
 * turns a raw level into an actionable "how far away" read.
 */
final readonly class LevelDistance
{
    public function __construct(
        public float $strike,
        public float $distance,    // strike − spot (signed)
        public float $distancePct, // distance as % of spot
        public int $oi,
    ) {}
}
