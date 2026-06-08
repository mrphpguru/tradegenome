<?php

namespace App\Domain\Preparation\Enums;

/**
 * The A/B/C branches of a trade plan (roadmap Phase 5).
 *
 * Bullish = Scenario A, Bearish = Scenario B, NoTrade = Scenario C.
 */
enum ScenarioType: string
{
    case Bullish = 'bullish';
    case Bearish = 'bearish';
    case NoTrade = 'no_trade';

    public function label(): string
    {
        return match ($this) {
            self::Bullish => 'Bullish',
            self::Bearish => 'Bearish',
            self::NoTrade => 'No Trade',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::Bullish => 'bg-green-100 text-green-800',
            self::Bearish => 'bg-red-100 text-red-800',
            self::NoTrade => 'bg-gray-100 text-gray-700',
        };
    }
}
