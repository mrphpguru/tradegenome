<?php

namespace App\Domain\MarketData\Liquidity\Enums;

/**
 * LE-1A · liquidity's lifecycle stage (LE-1A §4) — distinct from the strength `recency`
 * factor and the raw `age` field. Fresh = just formed/changed, Aging = older &
 * untouched, Consumed = recently swept. Drives the freshness multiplier on effective
 * strength and the Swept map role.
 */
enum LiquidityFreshness: string
{
    case Fresh    = 'fresh';
    case Aging    = 'aging';
    case Consumed = 'consumed';

    /**
     * Classify from the continuous freshness score + swept flag (LE-1A §4.2). A swept
     * level is Consumed regardless of score; otherwise a high score is Fresh, else Aging.
     */
    public static function fromScore(float $freshnessScore, bool $swept): self
    {
        if ($swept) {
            return self::Consumed;
        }

        return $freshnessScore >= 0.66 ? self::Fresh : self::Aging;
    }
}
