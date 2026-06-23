<?php

namespace App\Domain\MarketData\Opportunity\DTOs;

use App\Domain\MarketData\Opportunity\Enums\ReliabilityTier;

/**
 * OE-1 · the trader's OWN record behind an opportunity (the personal annotation that
 * MK-1 §11 requires every market signal to carry). Sourced only through
 * AnalyticsService — never a fabricated number. Below the sample floor `sufficient`
 * is false and `winRate`/`avgR` are null, so the card shows "Not enough data yet"
 * rather than inventing performance.
 */
final readonly class OpportunityReliability
{
    public function __construct(
        public ?float $winRate,      // 0..1, null when insufficient
        public int $sampleSize,
        public int $needed,
        public ?float $avgR,         // null when insufficient
        public ReliabilityTier $tier,
        public bool $sufficient,
    ) {}

    /** Below the sample floor — descriptive, no fabricated metric. */
    public static function insufficient(int $sampleSize, int $needed): self
    {
        return new self(
            winRate: null,
            sampleSize: $sampleSize,
            needed: $needed,
            avgR: null,
            tier: ReliabilityTier::Validating,
            sufficient: false,
        );
    }

    /** Win rate as a whole-number percentage, or null when insufficient. */
    public function winRatePercent(): ?int
    {
        return $this->winRate === null ? null : (int) round($this->winRate * 100);
    }
}
