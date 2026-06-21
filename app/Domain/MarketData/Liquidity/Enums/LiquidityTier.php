<?php

namespace App\Domain\MarketData\Liquidity\Enums;

/**
 * LE-1 · the strength tier of a zone (LE-1 §5). High/Medium/Low by strength percentile,
 * reusing the cockpit's shared confidence vocabulary so LE speaks the same language as
 * MSE/OE.
 */
enum LiquidityTier: string
{
    case High   = 'high';
    case Medium = 'medium';
    case Low    = 'low';

    public static function fromStrength(float $strength): self
    {
        return match (true) {
            $strength >= 0.66 => self::High,
            $strength >= 0.33 => self::Medium,
            default           => self::Low,
        };
    }
}
