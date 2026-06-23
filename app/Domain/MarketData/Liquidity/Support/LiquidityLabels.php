<?php

namespace App\Domain\MarketData\Liquidity\Support;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;

/**
 * LE-1A Step 6 · factual noun phrases for each liquidity source, shared by the builders
 * for "why significant" bullets and event sentences. Descriptive only — a level's name,
 * never advice, prediction, or directional opinion. (Not a presenter: these are factual
 * source nouns the builders compose; Card formatting comes later.)
 */
final class LiquidityLabels
{
    public static function noun(LiquiditySourceType $source): string
    {
        return match ($source) {
            LiquiditySourceType::PrevDayHigh => 'previous day high',
            LiquiditySourceType::PrevDayLow => 'previous day low',
            LiquiditySourceType::WeeklyHigh => 'weekly high',
            LiquiditySourceType::WeeklyLow => 'weekly low',
            LiquiditySourceType::SessionHigh => 'session high',
            LiquiditySourceType::SessionLow => 'session low',
            LiquiditySourceType::SwingHigh => 'swing high',
            LiquiditySourceType::SwingLow => 'swing low',
            LiquiditySourceType::EqualHighs => 'equal highs',
            LiquiditySourceType::EqualLows => 'equal lows',
            LiquiditySourceType::GapArea => 'gap area',
            LiquiditySourceType::RoundNumber => 'round number',
            LiquiditySourceType::OiCallWall => 'call wall',
            LiquiditySourceType::OiPutWall => 'put wall',
            LiquiditySourceType::OiMigrationZone => 'OI migration zone',
        };
    }
}
