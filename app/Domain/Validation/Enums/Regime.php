<?php

namespace App\Domain\Validation\Enums;

/**
 * Market regime a trade/call occurred in (Validation context). Validation classifies this
 * from candle data it reads via DatasetGateway — it owns its own (candle-based) classifier,
 * deliberately not importing the MD-3 RegimeClassifier (see docs/strategy-lab/VALIDATION_CONTEXT_DESIGN.md).
 */
enum Regime: string
{
    case TrendingUp    = 'trending_up';
    case TrendingDown  = 'trending_down';
    case RangeBound    = 'range_bound';
    case Volatile      = 'volatile';
    case LowVolatility = 'low_volatility';
    case Unknown       = 'unknown';

    public function isKnown(): bool
    {
        return $this !== self::Unknown;
    }

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
