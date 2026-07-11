<?php

namespace App\Domain\MarketData\Structure\Strategy;

use App\Domain\MarketData\CrossEngine\ConditionEvidence;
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

    /**
     * The evidence behind a price condition — the actual facts/values seen as of bar $i. `met` is taken
     * from holds() so it never diverges from the backtester; only the detail line is built here.
     *
     * @param  array{type:string,dir?:string,lookback?:int}  $cond
     * @param  array{high:float,low:float,close:float}  $bar
     */
    public function explain(array $cond, string $symbol, string $timeframe, int $i, array $bar): ConditionEvidence
    {
        $met = $this->holds($cond, $symbol, $timeframe, $i, $bar);
        $dir = $cond['dir'] ?? 'bullish';
        $lookback = $cond['lookback'] ?? 10;

        return match ($cond['type']) {
            'bos' => $this->explainRecent($met, $symbol, $timeframe, 'structure.bos', $dir, $i, $lookback, 'BOS'),
            'choch' => $this->explainRecent($met, $symbol, $timeframe, 'structure.choch', $dir, $i, $lookback, 'CHoCH'),
            'trend' => $this->explainTrend($symbol, $timeframe, $i, $dir),
            'fvg_live' => $this->explainLive($met, $this->anyLive($symbol, $timeframe, 'imbalance.fvg', $dir, $i, $lookback), $dir, $lookback, 'FVG'),
            'ob_live' => $this->explainLive($met, $this->liveOrderBlocks($symbol, $timeframe, $dir, $i), $dir, $lookback, 'order block'),
            'price_in_ob' => $this->explainPriceInOb($symbol, $timeframe, $dir, $i, $bar),
            default => ConditionEvidence::from($met, 'Evaluated'),
        };
    }

    private function explainRecent(bool $met, string $symbol, string $tf, string $type, string $dir, int $i, int $lookback, string $label): ConditionEvidence
    {
        if (! $met) {
            return ConditionEvidence::unmet("No {$dir} {$label} in last {$lookback} bars");
        }

        $fact = StructureFact::query()
            ->where('symbol', $symbol)->where('timeframe', $tf)->where('fact_type', $type)->where('direction', $dir)
            ->where('confirmed_at_index', '<=', $i)->where('confirmed_at_index', '>=', $i - $lookback)
            ->orderByDesc('confirmed_at_index')->first();

        $ago = $fact ? max(0, $i - (int) $fact->confirmed_at_index) : 0;

        return ConditionEvidence::met("{$dir} {$label} confirmed {$ago} bar".($ago === 1 ? '' : 's').' ago');
    }

    private function explainTrend(string $symbol, string $tf, int $i, string $dir): ConditionEvidence
    {
        $actual = $this->trend->asOf($symbol, $tf, $i);
        $need = $dir === 'bullish' ? 'up' : 'down';

        return ConditionEvidence::from($actual === $need, "Trend is {$actual} · need {$need}");
    }

    /** @param StructureFact[] $live */
    private function explainLive(bool $met, array $live, string $dir, int $lookback, string $label): ConditionEvidence
    {
        $n = count($live);
        if ($n === 0) {
            return ConditionEvidence::unmet("No live {$dir} {$label} in last {$lookback} bars");
        }

        return ConditionEvidence::from($met, "{$n} live {$dir} {$label}".($n === 1 ? '' : 's'));
    }

    /** @param array{high:float,low:float,close:float} $bar */
    private function explainPriceInOb(string $symbol, string $tf, string $dir, int $i, array $bar): ConditionEvidence
    {
        $obs = $this->liveOrderBlocks($symbol, $tf, $dir, $i);
        if ($obs === []) {
            return ConditionEvidence::unmet("No live {$dir} order block to retest");
        }

        $close = (float) $bar['close'];
        $nearestGap = null;
        $nearestZone = '';

        foreach ($obs as $ob) {
            $top = (float) $ob->price_ref['values']['top'];
            $bottom = (float) $ob->price_ref['values']['bottom'];
            $zone = $this->num($bottom).'–'.$this->num($top);

            if ($bar['low'] <= $top && $bar['high'] >= $bottom) {
                return ConditionEvidence::met("Price {$this->num($close)} inside {$dir} OB {$zone}", 0.0);
            }

            $gap = $close < $bottom ? $bottom - $close : $close - $top;
            if ($nearestGap === null || $gap < $nearestGap) {
                $nearestGap = $gap;
                $nearestZone = $zone;
            }
        }

        return ConditionEvidence::unmet("Price {$this->num($close)} — nearest {$dir} OB {$nearestZone}, {$this->num($nearestGap)} away", $nearestGap);
    }

    /** Instrument-agnostic price format: whole numbers for index-scale, 2 dp for small-tick. */
    private function num(?float $v): string
    {
        if ($v === null) {
            return '—';
        }

        return abs($v) >= 100 ? number_format($v, 0) : number_format($v, 2);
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
