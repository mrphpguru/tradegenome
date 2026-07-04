<?php

namespace App\Domain\MarketData\Structure\Strategy;

use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Query\StateResolver;
use App\Domain\MarketData\Structure\Query\TrendProjection;

/**
 * Evaluates a price-structure strategy condition as of a bar — entirely from stored facts, with ZERO
 * candle scanning (docs/smc-engine-clasic/20). This is the payoff of the platform: a strategy asks the
 * store questions ("is there a bullish BOS?", "an unmitigated bullish order block?") instead of
 * re-deriving structure from candles. Every query honours as-of-T (confirmed_at ≤ bar), so a backtest
 * cannot look ahead.
 *
 * A condition is `['type' => …, 'dir' => 'bullish'|'bearish', 'lookback' => int]`. Only `price_in_ob`
 * reads the current bar's price (to test the retest), which is the strategy's single price input.
 */
final class StructureConditionEvaluator
{
    public function __construct(
        private readonly StateResolver $state,
        private readonly TrendProjection $trend,
    ) {}

    /**
     * @param  array{type:string,dir?:string,lookback?:int}  $cond
     * @param  array{high:float,low:float,close:float}  $bar
     */
    public function holds(array $cond, string $symbol, string $timeframe, int $i, array $bar): bool
    {
        $dir = $cond['dir'] ?? 'bullish';
        $lookback = $cond['lookback'] ?? 10;

        return match ($cond['type']) {
            'bos' => $this->existsRecent($symbol, $timeframe, 'structure.bos', $dir, $i, $lookback),
            'choch' => $this->existsRecent($symbol, $timeframe, 'structure.choch', $dir, $i, $lookback),
            'trend' => $this->trend->asOf($symbol, $timeframe, $i) === ($dir === 'bullish' ? 'up' : 'down'),
            'fvg_live' => $this->anyLive($symbol, $timeframe, 'imbalance.fvg', $dir, $i, $lookback) !== [],
            'ob_live' => $this->liveOrderBlocks($symbol, $timeframe, $dir, $i) !== [],
            'price_in_ob' => $this->priceInLiveOb($symbol, $timeframe, $dir, $i, $bar),
            default => false,
        };
    }

    private function existsRecent(string $symbol, string $tf, string $type, string $dir, int $i, int $lookback): bool
    {
        return StructureFact::query()
            ->where('symbol', $symbol)->where('timeframe', $tf)->where('fact_type', $type)->where('direction', $dir)
            ->where('confirmed_at_index', '<=', $i)->where('confirmed_at_index', '>=', $i - $lookback)
            ->exists();
    }

    /** Facts of a type/dir that formed within lookback and are still `live` as of bar i. @return StructureFact[] */
    private function anyLive(string $symbol, string $tf, string $type, string $dir, int $i, int $lookback): array
    {
        $facts = StructureFact::query()
            ->where('symbol', $symbol)->where('timeframe', $tf)->where('fact_type', $type)->where('direction', $dir)
            ->where('confirmed_at_index', '<=', $i)->where('confirmed_at_index', '>=', $i - $lookback)
            ->get();

        return $facts->filter(fn (StructureFact $f) => $this->state->state($f, $i) === 'live')->values()->all();
    }

    /** Live (unmitigated, unbroken) order blocks of dir as of bar i. @return StructureFact[] */
    private function liveOrderBlocks(string $symbol, string $tf, string $dir, int $i): array
    {
        $obs = StructureFact::query()
            ->where('symbol', $symbol)->where('timeframe', $tf)->where('fact_type', 'orderflow.order_block')->where('direction', $dir)
            ->where('confirmed_at_index', '<=', $i)
            ->get();

        return $obs->filter(fn (StructureFact $f) => $this->state->state($f, $i) === 'live')->values()->all();
    }

    /** @param array{high:float,low:float,close:float} $bar */
    private function priceInLiveOb(string $symbol, string $tf, string $dir, int $i, array $bar): bool
    {
        foreach ($this->liveOrderBlocks($symbol, $tf, $dir, $i) as $ob) {
            $top = (float) $ob->price_ref['values']['top'];
            $bottom = (float) $ob->price_ref['values']['bottom'];
            if ($bar['low'] <= $top && $bar['high'] >= $bottom) {
                return true;
            }
        }

        return false;
    }
}
