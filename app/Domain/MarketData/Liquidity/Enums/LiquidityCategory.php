<?php

namespace App\Domain\MarketData\Liquidity\Enums;

/**
 * LE-1 · what kind of liquidity a source is — drives which scoring factors apply
 * (LE-1 §3/§5). Structural = price-memory levels, Psychological = round numbers,
 * Derivative = option-chain (OI) levels. Append-only.
 */
enum LiquidityCategory: string
{
    case Structural    = 'structural';
    case Psychological = 'psychological';
    case Derivative    = 'derivative';
}
