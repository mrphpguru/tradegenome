<?php

namespace App\Domain\MarketData\Structure\Query;

use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Models\StructureFact;

/**
 * Trend as a projection over the BOS/CHoCH fact stream (docs/smc-engine-clasic/10, 05) — never a
 * stored mutable field. As of a bar, trend is the direction of the most recently confirmed BOS or
 * CHoCH; `neutral` before any structural break. Because it is parameterized by the as-of bar, the
 * same facts yield `up` at one bar and `down` at a later one with nothing mutated.
 */
final class TrendProjection
{
    /** @return 'up'|'down'|'neutral' */
    public function asOf(string $symbol, string $timeframe, int $asOfIndex): string
    {
        $latest = StructureFact::query()
            ->where('symbol', strtoupper($symbol))
            ->where('timeframe', $timeframe)
            ->whereIn('fact_type', ['structure.bos', 'structure.choch'])
            ->where('confirmed_at_index', '<=', $asOfIndex)
            ->orderByDesc('confirmed_at_index')
            ->orderByDesc('id')
            ->first();

        if ($latest === null) {
            return 'neutral';
        }

        return $latest->direction === Direction::Bullish ? 'up' : 'down';
    }
}
