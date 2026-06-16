<?php

namespace App\Domain\MarketData\DTOs;

/**
 * MK-1 lightweight Active Setup — a library pattern firing on the latest frame, with
 * a trust tier from its recorded history (never a naked "active" label). `tier` is
 * High / Medium / Low by occurrence count, or "Validating" below the trust floor.
 */
final readonly class CockpitSetup
{
    public function __construct(
        public string $name,
        public string $direction,
        public string $tier,
        public int $occurrences,
    ) {}
}
