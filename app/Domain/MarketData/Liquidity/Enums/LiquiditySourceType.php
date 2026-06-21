<?php

namespace App\Domain\MarketData\Liquidity\Enums;

/**
 * LE-1 · the 15 liquidity sources (LE-1 §3). The WHOLE taxonomy ships in the enum from
 * day one — LE-1A only phases which detectors are implemented/enabled, never removes a
 * case (CTO decision). Append-only contract: zones, snapshots and the toggle depend on
 * these values not drifting.
 */
enum LiquiditySourceType: string
{
    // Structural — price-memory levels
    case PrevDayHigh     = 'prev_day_high';
    case PrevDayLow      = 'prev_day_low';
    case WeeklyHigh      = 'weekly_high';
    case WeeklyLow       = 'weekly_low';
    case SessionHigh     = 'session_high';
    case SessionLow      = 'session_low';
    case SwingHigh       = 'swing_high';
    case SwingLow        = 'swing_low';
    case EqualHighs      = 'equal_highs';
    case EqualLows       = 'equal_lows';
    case GapArea         = 'gap_area';
    // Psychological
    case RoundNumber     = 'round_number';
    // Derivative — option-chain (OI)
    case OiCallWall      = 'oi_call_wall';
    case OiPutWall       = 'oi_put_wall';
    case OiMigrationZone = 'oi_migration_zone';

    public function category(): LiquidityCategory
    {
        return match ($this) {
            self::RoundNumber => LiquidityCategory::Psychological,
            self::OiCallWall, self::OiPutWall, self::OiMigrationZone => LiquidityCategory::Derivative,
            default => LiquidityCategory::Structural,
        };
    }

    /** True for option-chain sources (auto-disabled when an instrument has no chain). */
    public function isDerivative(): bool
    {
        return $this->category() === LiquidityCategory::Derivative;
    }

    /**
     * The sources LE-1A Phase 1 implements + enables by default (LE-1A §3, with OI
     * Migration promoted to Phase 1). The other five remain valid enum cases whose
     * detectors activate in Phase 2/3 — no architecture change.
     *
     * @return array<int, self>
     */
    public static function phase1Defaults(): array
    {
        return [
            self::PrevDayHigh, self::PrevDayLow,
            self::SessionHigh, self::SessionLow,
            self::RoundNumber,
            self::SwingHigh, self::SwingLow,
            self::OiCallWall, self::OiPutWall, self::OiMigrationZone,
        ];
    }
}
