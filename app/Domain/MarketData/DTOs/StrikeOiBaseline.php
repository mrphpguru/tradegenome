<?php

namespace App\Domain\MarketData\DTOs;

/**
 * One strike's previous-trading-day OI reference (MF-16). Used to compute overnight ΔOI without
 * depending on "the previous capture" (which silently produces a false reading across a capture
 * gap — the bug this exists to avoid, per the market-data warehouse audit 2026-07-27).
 */
final readonly class StrikeOiBaseline
{
    public function __construct(
        public float $strike,
        public int $ceOi,
        public int $peOi,
    ) {}
}
