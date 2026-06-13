<?php

namespace App\Domain\Validation\Enums;

/**
 * Preset evaluation horizons for scoring an influencer call (Validation context). Calls
 * differ — an intraday scalp, a swing, a positional trade — so the window is configurable;
 * these are convenience presets and the scoring service also accepts a custom day count.
 */
enum ScoringHorizon: string
{
    case OneDay    = '1d';
    case ThreeDays = '3d';
    case FiveDays  = '5d';
    case TenDays   = '10d';

    public function days(): int
    {
        return match ($this) {
            self::OneDay    => 1,
            self::ThreeDays => 3,
            self::FiveDays  => 5,
            self::TenDays   => 10,
        };
    }

    public function label(): string
    {
        return $this->days().'-day';
    }
}
