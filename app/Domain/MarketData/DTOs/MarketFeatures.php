<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;

/**
 * MSE-1A · the normalized, dimensionless feature vector the detectors consume.
 * Everything here is scale-invariant (ATR-relative / ratio / percentile / count)
 * so the same thresholds classify NIFTY and Natural Gas alike. `atr` is the
 * normalization base only — detectors must NOT read it directly (it carries the
 * instrument's price scale); it is exposed for evidence/audit. Computed on read by
 * MarketFeatureSet; never stored (marketdataarchitecture.md).
 */
final readonly class MarketFeatures
{
    public function __construct(
        public int $barCount,
        public ?CarbonImmutable $lastBarAt,
        public float $atr,                  // price-scale base (not for detectors)
        public float $atrPctile,            // 0..1 percentile of ATR vs lookback
        public float $atrSlope,             // signed: ATR(now) − ATR(earlier)
        public float $netMoveAtr,           // signed net move over trendLookback, in ATR units
        public float $directionalRatio,     // 0..1 efficiency (|net| / Σ|step|)
        public float $rangeContainment,     // 0..1
        public int $boundaryTouchesHi,
        public int $boundaryTouchesLo,
        public float $squeezeRatio,         // 0..1 band-width percentile (low = squeeze)
        public int $insideBarRun,           // consecutive narrowing bars
        public float $rangeExpansionRatio,  // recent range ÷ prior range (>1 = expanding)
        public float $closeTravelRatio,     // Σ|close step| ÷ band — how much price actually oscillates
        public float $boundaryHi,
        public float $boundaryLo,
    ) {}

    /** @return array<string, float|int|null> */
    public function toArray(): array
    {
        return [
            'barCount' => $this->barCount,
            'atr' => $this->atr,
            'atrPctile' => $this->atrPctile,
            'atrSlope' => $this->atrSlope,
            'netMoveAtr' => $this->netMoveAtr,
            'directionalRatio' => $this->directionalRatio,
            'rangeContainment' => $this->rangeContainment,
            'boundaryTouchesHi' => $this->boundaryTouchesHi,
            'boundaryTouchesLo' => $this->boundaryTouchesLo,
            'squeezeRatio' => $this->squeezeRatio,
            'insideBarRun' => $this->insideBarRun,
            'rangeExpansionRatio' => $this->rangeExpansionRatio,
            'closeTravelRatio' => $this->closeTravelRatio,
            'boundaryHi' => $this->boundaryHi,
            'boundaryLo' => $this->boundaryLo,
        ];
    }
}
