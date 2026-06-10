<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Everything derived-on-read from a stored option-chain capture: PCR (full / ATM /
 * ±band), max pain, an ATM-straddle expected range, underlying OI buildup, and the
 * per-strike rows with ΔOI vs the reference (day-open) capture. Nothing here is
 * stored — recomputed from option_chain_captures / _strikes each read.
 */
final readonly class OptionChainView
{
    /** @param Collection<int, ChainStrikeView> $strikes */
    public function __construct(
        public string $underlying,
        public string $exchange,
        public string $expiry,
        public CarbonImmutable $capturedAt,
        public ?CarbonImmutable $referenceAt,
        public ?float $futureRef,
        public ?float $atmStrike,
        public ?float $pcrFull,
        public ?float $pcrAtm,
        public ?float $pcrBand,
        public int $bandSpan,
        public ?float $maxPain,
        public ?float $expectedLow,
        public ?float $expectedHigh,
        public ?OiBuildup $buildup,
        public Collection $strikes,
    ) {}

    /** @return Collection<int, ChainStrikeView> strikes with the largest CE OI added (resistance building) */
    public function topCeAdditions(int $n = 3): Collection
    {
        return $this->strikes->sortByDesc('ceOiChange')->take($n)->values();
    }

    /** @return Collection<int, ChainStrikeView> strikes with the largest PE OI added (support building) */
    public function topPeAdditions(int $n = 3): Collection
    {
        return $this->strikes->sortByDesc('peOiChange')->take($n)->values();
    }
}
