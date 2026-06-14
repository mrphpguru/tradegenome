<?php

namespace App\Domain\Validation\Enums;

/**
 * Statistical confidence in a metric, by sample size (Validation context). A pure label
 * here — the sample-size thresholds that assign it live with the metrics calculator (V4),
 * mirroring the MD-3 Phase 4D discipline (a 54% on n=11 is not a 54% on n=1100).
 */
enum ConfidenceTier: string
{
    case High   = 'high';
    case Medium = 'medium';
    case Low    = 'low';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** Map a trader's 1–10 pre-test confidence onto a tier. */
    public static function fromScore(?int $score): self
    {
        return match (true) {
            $score === null => self::Low,
            $score >= 7 => self::High,
            $score >= 4 => self::Medium,
            default => self::Low,
        };
    }
}
