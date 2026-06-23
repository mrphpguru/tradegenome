<?php

namespace App\Domain\MarketData\Liquidity\Enums;

/**
 * LE-1 · a zone's factual position relative to the current price — Above / Below / At.
 * Never a market call ("resistance favours shorts"); just geometry. OI walls carry a
 * lean elsewhere, but the trader-facing direction is this factual relation to spot.
 */
enum ZoneDirection: string
{
    case Above = 'above';
    case Below = 'below';
    case At    = 'at';

    /** Factual classification of a zone price vs the current price (epsilon = "at" band). */
    public static function relative(float $zonePrice, float $currentPrice, float $epsilon = 0.0): self
    {
        if (abs($zonePrice - $currentPrice) <= $epsilon) {
            return self::At;
        }

        return $zonePrice > $currentPrice ? self::Above : self::Below;
    }
}
