<?php

namespace App\Domain\MarketData\Structure\DTOs;

/**
 * One side of Price Position (PD-1 · TG-PS-001) — the nearest open Demand or Supply zone relative to
 * the current price. Display-shaped: the read model has already picked the nearest qualifying zone
 * (§5 rules) and formatted it. Answers the Governing Principle's one question — "where is price,
 * relative to the nearest actionable demand and supply?" — for a single side.
 */
final readonly class ZonePositionMarker
{
    public function __construct(
        public string $type,      // 'FVG' | 'Order Block'
        public string $range,     // '24,000.00 – 24,050.00' (bottom – top)
        public string $distance,  // '142 pts below' | '85 pts above' | 'at price'
    ) {}
}
