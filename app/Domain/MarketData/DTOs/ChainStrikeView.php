<?php

namespace App\Domain\MarketData\DTOs;

/**
 * One strike in a derived option-chain view: current CE/PE OI + LTP, and the OI
 * change since the reference capture (day-open) — positive = OI added (writing),
 * negative = OI shed (covering/unwinding).
 */
final readonly class ChainStrikeView
{
    public function __construct(
        public float $strike,
        public int $ceOi,
        public ?float $ceLtp,
        public int $ceOiChange,
        public int $peOi,
        public ?float $peLtp,
        public int $peOiChange,
    ) {}
}
