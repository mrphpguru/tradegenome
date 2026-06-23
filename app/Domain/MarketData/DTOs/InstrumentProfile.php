<?php

namespace App\Domain\MarketData\DTOs;

use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\Trades\Enums\Market;

/**
 * MSE-1A · the only place instrument-specific knowledge lives. Detectors hold no
 * literals — every threshold and detector weight comes from here, so NIFTY (low-ATR
 * index) and Natural Gas (high-ATR commodity) differ by data, not by code. Named
 * constructors live in InstrumentProfileRegistry.
 *
 * Lookbacks are expressed in BARS on the working timeframe (MVP keeps it concrete).
 *
 * @param array<string, float> $trendingWeights     keys: move, efficiency
 * @param array<string, float> $rangeWeights        keys: containment, noProgress, touches, inefficiency
 * @param array<string, float> $expansionWeights    keys: vol, rising, expanding
 * @param array<string, float> $compressionWeights  keys: squeeze, lowVol, insideBars
 */
final readonly class InstrumentProfile
{
    public function __construct(
        public string $symbol,
        public string $assetClass,          // 'index' | 'commodity_fut'
        public Market $market,
        public Timeframe $workingTimeframe,
        public int $atrPeriod,
        public int $atrPctileLookback,      // bars
        public int $trendLookback,          // bars
        public float $trendMoveAtr,         // net move (in ATR units) to call a trend
        public float $rangeContainMin,
        public float $squeezePctileMax,
        public int $minInsideBars,
        public int $warmupBars,
        public int $staleAfterMinutes,
        public int $dwellBars,              // consecutive evals before a transition commits
        public float $switchMargin,         // fit margin required to commit a transition
        public array $trendingWeights,
        public array $rangeWeights,
        public array $expansionWeights,
        public array $compressionWeights,
    ) {}
}
