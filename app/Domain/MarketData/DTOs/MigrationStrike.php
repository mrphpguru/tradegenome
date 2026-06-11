<?php

namespace App\Domain\MarketData\DTOs;

/**
 * One strike's OI migration from the day's baseline to the current capture: open vs
 * current CE/PE OI, the delta, and the writer signal per side. CE↑ = Call Writing
 * (resistance), CE↓ = Call Covering; PE↑ = Put Writing (support), PE↓ = Put Unwinding.
 */
final readonly class MigrationStrike
{
    public function __construct(
        public float $strike,
        public int $openCe,
        public int $curCe,
        public int $ceDelta,
        public string $ceSignal,
        public int $openPe,
        public int $curPe,
        public int $peDelta,
        public string $peSignal,
        public bool $isCurAtm,
        public bool $isOpenAtm,
    ) {}
}
