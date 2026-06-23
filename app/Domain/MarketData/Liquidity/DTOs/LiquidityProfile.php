<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\Trades\Enums\Market;

/**
 * LE-1 · all per-instrument liquidity knowledge in one place (the LE analogue of MSE's
 * InstrumentProfile) — the ONLY place instrument-specific thresholds live, so detectors
 * and the scorer carry no literals. Everything is dimensionless / ATR-relative so the
 * same profile shape classifies NIFTY and Natural Gas alike.
 *
 * `enabledSources` is the phase/instrument toggle (LE-1A §2): which detectors run. A
 * Phase-2/3 source is simply absent from this array until its detector activates — no
 * engine change. The full LiquiditySourceType taxonomy always exists; this list says
 * what is switched on.
 *
 * @param array<int, LiquiditySourceType>  $enabledSources
 * @param array<string, float>             $strengthWeights   recency/touches/reaction/oiSize/proximity/confluence
 * @param array<string, float>             $freshnessHalfLife per-tier half-lives (bars): 'price', 'oi'
 * @param array<string, float>             $freshnessMultiplier 'freshMax','agingMin','consumed'
 */
final readonly class LiquidityProfile
{
    /**
     * @param array<int, LiquiditySourceType> $enabledSources
     * @param array<string, float> $strengthWeights
     * @param array<string, float> $freshnessHalfLife
     * @param array<string, float> $freshnessMultiplier
     */
    public function __construct(
        public string $symbol,
        public string $assetClass,            // 'index' | 'commodity_fut'
        public Market $market,
        public Timeframe $workingTimeframe,
        public array $enabledSources,
        public array $strengthWeights,
        public float $roundStep,              // round-number grid (e.g. 50/100 NIFTY, 5/10 NG)
        public int $swingLookback,            // N-bar pivot strength
        public float $mergeToleranceAtr,      // confluence merge window (ATR units)
        public float $equalLevelToleranceAtr, // equal-high/low cluster tolerance (Phase 3)
        public float $barrierFloor,           // min strength to qualify as a barrier
        public float $testBandAtr,            // ≤ this ⇒ "Testing"
        public float $approachBandAtr,        // ≤ this ⇒ "Approaching"
        public float $vacuumBandAtr,          // > this to nearest ⇒ "Vacuum"
        public array $freshnessHalfLife,      // ['price'=>bars, 'oi'=>bars]
        public float $consumedFloor,          // freshness multiplier when swept (~0.1)
        public array $freshnessMultiplier,    // ['freshMax'=>1.2,'agingMin'=>0.6,'consumed'=>0.1]
        public int $warmupBars,
        public int $staleAfterMinutes,
    ) {}

    public function isEnabled(LiquiditySourceType $source): bool
    {
        return in_array($source, $this->enabledSources, true);
    }
}
