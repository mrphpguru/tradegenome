<?php

namespace App\Domain\Validation\Enums;

/**
 * The market inefficiency a strategy claims to exploit (Strategy Thesis, Step 0.5) — the
 * causal "why it should work". If a trader can't name one, it's a coincidence, not an edge.
 * Tagging every study by edge lets TradeGenome later report which *kinds* of edge actually pay
 * a given trader (Pillars 1 & 2). The OI-family theses map to real price+OI states.
 */
enum EdgeThesis: string
{
    case TrendPersistence = 'trend_persistence';
    case MeanReversion = 'mean_reversion';
    case ShortCovering = 'short_covering';
    case LongBuildup = 'long_buildup';
    case LongUnwinding = 'long_unwinding';
    case ShortBuildup = 'short_buildup';
    case OiMigration = 'oi_migration';
    case VolatilityExpansion = 'volatility_expansion';
    case VolatilityContraction = 'volatility_contraction';
    case Seasonal = 'seasonal';
    case FundamentalEvent = 'fundamental_event';
    case LiquidityImbalance = 'liquidity_imbalance';
    case Other = 'other';

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }

    /** OI-derived edges — tie into the Pillar 2 OI engine (price + open-interest states). */
    public function isOiBased(): bool
    {
        return in_array($this, [
            self::ShortCovering, self::LongBuildup, self::LongUnwinding,
            self::ShortBuildup, self::OiMigration,
        ], true);
    }
}
