<?php

namespace App\Domain\MarketData\DTOs;

/**
 * Session-wide writer flow: OI added (writing) vs shed (covering/unwinding) on each
 * side since the baseline, the net per side, and a one-line bias read. The
 * institutional-flow panel's numbers.
 */
final readonly class FlowAggregation
{
    public function __construct(
        public int $ceWritten,
        public int $ceCovered,
        public int $peWritten,
        public int $peUnwound,
        public int $netCe,
        public int $netPe,
        public string $bias,
    ) {}
}
