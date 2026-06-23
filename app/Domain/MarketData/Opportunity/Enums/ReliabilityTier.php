<?php

namespace App\Domain\MarketData\Opportunity\Enums;

/**
 * OE-1 · the trust tier of an opportunity's Reliability — a statement about how much
 * of the trader's own record stands behind it, by sample size, NOT a judgment of
 * performance. `Validating` is the honest below-floor tier (n < the minimum sample),
 * mirroring the trust ladder used by MK-1's CockpitSetup.
 */
enum ReliabilityTier: string
{
    case High       = 'high';
    case Medium     = 'medium';
    case Low        = 'low';
    case Validating = 'validating';

    /** Tier from the trader's own sample size only (trust grows with data, not with wins). */
    public static function fromSample(int $sampleSize, int $needed): self
    {
        return match (true) {
            $sampleSize < $needed => self::Validating,
            $sampleSize >= 20     => self::High,
            $sampleSize >= 10     => self::Medium,
            default               => self::Low,
        };
    }
}
