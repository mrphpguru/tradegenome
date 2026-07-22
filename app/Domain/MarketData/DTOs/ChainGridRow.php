<?php

namespace App\Domain\MarketData\DTOs;

/**
 * One strike row of the advanced option-chain grid — CE on the left, PE on the right.
 * All values derive-on-read from a stored capture: OI/LTP/Volume are raw; the *Change
 * fields are % vs the day-open reference capture; IV/Delta are Black-76 (forward model)
 * on the stored LTP + future_ref. Any field may be null when the input is missing
 * (illiquid wing, no reference capture, unsolvable IV).
 */
final readonly class ChainGridRow
{
    public function __construct(
        public float $strike,
        public bool $isAtm,
        public bool $ceItm,
        public bool $peItm,
        // CE (call) side
        public int $ceOi,
        public ?float $ceOiChangePct,
        public int $ceVolume,
        public ?float $ceLtp,
        public ?float $ceLtpChangePct,
        public ?float $ceIv,
        public ?float $ceDelta,
        public ?int $ceOiRank,
        // PE (put) side
        public int $peOi,
        public ?float $peOiChangePct,
        public int $peVolume,
        public ?float $peLtp,
        public ?float $peLtpChangePct,
        public ?float $peIv,
        public ?float $peDelta,
        public ?int $peOiRank,
        // per-strike
        public ?float $pcr,
    ) {}
}
