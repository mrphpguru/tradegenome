<?php

namespace App\Domain\Preparation\Enums;

enum MarketBias: string
{
    case Bullish = 'bullish';
    case Bearish = 'bearish';
    case Neutral = 'neutral';

    public function label(): string
    {
        return match ($this) {
            self::Bullish => 'Bullish',
            self::Bearish => 'Bearish',
            self::Neutral => 'Neutral',
        };
    }

    /** Tailwind classes for a small bias badge. */
    public function badgeClass(): string
    {
        return match ($this) {
            self::Bullish => 'bg-green-100 text-green-800',
            self::Bearish => 'bg-red-100 text-red-800',
            self::Neutral => 'bg-gray-100 text-gray-700',
        };
    }
}
