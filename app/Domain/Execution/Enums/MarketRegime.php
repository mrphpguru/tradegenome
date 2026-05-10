<?php

namespace App\Domain\Execution\Enums;

enum MarketRegime: string
{
    case TrendingUp   = 'trending_up';
    case TrendingDown = 'trending_down';
    case Ranging      = 'ranging';
    case Volatile     = 'volatile';
    case Quiet        = 'quiet';

    public function label(): string
    {
        return match ($this) {
            self::TrendingUp   => 'Trending Up',
            self::TrendingDown => 'Trending Down',
            self::Ranging      => 'Ranging',
            self::Volatile     => 'Volatile',
            self::Quiet        => 'Quiet',
        };
    }
}
