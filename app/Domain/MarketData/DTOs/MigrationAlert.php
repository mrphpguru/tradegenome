<?php

namespace App\Domain\MarketData\DTOs;

/**
 * An adaptive-threshold alert: a notable OI addition, wall migration, or ATM shift.
 * Thresholds are derived per instrument (top-percentile / × average), so the same
 * engine fires sensibly across NIFTY, BANKNIFTY, MCX Crude/NatGas, etc.
 */
final readonly class MigrationAlert
{
    public function __construct(
        public string $type,     // OI addition | Resistance wall | Support wall | ATM shift
        public ?float $strike,
        public ?string $side,    // CE | PE | null
        public int $delta,
        public string $note,
    ) {}
}
