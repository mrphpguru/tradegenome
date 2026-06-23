<?php

namespace App\Domain\MarketData\Liquidity\Enums;

/**
 * LE-1A · the kind of "Next Thing To Watch" event (LE-1 §9, LE-1A §7). Distance-driven
 * (Testing/Approaching/Between/Vacuum) plus the two freshness-driven kinds (Formed/
 * Swept). `None` when there is nothing to surface. Descriptive only — the presenter
 * turns these into factual labels, never predictions.
 */
enum LiquidityEventKind: string
{
    case Testing     = 'testing';
    case Approaching = 'approaching';
    case Between     = 'between';
    case Vacuum      = 'vacuum';
    case Formed      = 'formed';
    case Swept       = 'swept';
    case None        = 'none';

    /** True for the freshness-driven kinds (a level forming or being taken). */
    public function isFreshnessDriven(): bool
    {
        return $this === self::Formed || $this === self::Swept;
    }
}
