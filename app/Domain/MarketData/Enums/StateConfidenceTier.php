<?php

namespace App\Domain\MarketData\Enums;

/**
 * Confidence tier for a state reading. Thresholds per MSE-1A §4. Mirrors the
 * High/Medium/Low trust vocabulary used elsewhere in the cockpit so the surface
 * speaks one confidence language.
 */
enum StateConfidenceTier: string
{
    case High         = 'high';
    case Medium       = 'medium';
    case Low          = 'low';
    case Insufficient = 'insufficient';

    public static function fromConfidence(float $confidence): self
    {
        return match (true) {
            $confidence >= 0.70 => self::High,
            $confidence >= 0.45 => self::Medium,
            $confidence >= 0.25 => self::Low,
            default             => self::Insufficient,
        };
    }

    /** Only High/Medium are trustworthy enough to gate setup visibility. */
    public function gatesSetups(): bool
    {
        return $this === self::High || $this === self::Medium;
    }
}
