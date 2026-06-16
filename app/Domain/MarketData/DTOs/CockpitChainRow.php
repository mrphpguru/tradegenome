<?php

namespace App\Domain\MarketData\DTOs;

/**
 * MK-1 Pro view — one strike in the focused option chain (±N around ATM). Pre-derived
 * from ChainStrikeView so the Pro chain table stays pure presentation: current CE/PE
 * OI, the ΔOI buildup since the day-open capture, and the wall / ATM flags. Part of the
 * single assembler payload — Simple hides it, Pro renders it ("one payload, two depths").
 */
final readonly class CockpitChainRow
{
    public function __construct(
        public float $strike,
        public int $ceOi,
        public int $ceOiChange,
        public int $peOi,
        public int $peOiChange,
        public bool $isAtm,
        public bool $isCallWall,
        public bool $isPutWall,
    ) {}
}
