<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

/**
 * LE-1 · the per-factor scores behind a zone's Liquidity Strength (LE-1 §5). Recorded
 * so the card/tooltip can explain WHY a level scored as it did — "explainable to a
 * trader" is a hard requirement. Each factor is 0..1; inapplicable factors are 0 with
 * their weight redistributed by the scorer.
 */
final readonly class StrengthBreakdown
{
    public function __construct(
        public float $recency,     // newer / recently-touched
        public float $touches,     // swing touches at the level
        public float $reaction,    // size of the rejection that formed it (ATR units, normalized)
        public float $oiSize,      // OI as a chain percentile (Derivative zones only)
        public float $proximity,   // closeness to current price (relevance term)
        public float $confluence,  // count of contributing sources (saturating)
    ) {}
}
