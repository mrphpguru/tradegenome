<?php

namespace App\Domain\MarketData\Structure\Strategy;

use App\Domain\MarketData\CrossEngine\CrossEngineConditionRouter;
use App\Domain\MarketData\CrossEngine\OptionScope;
use Carbon\CarbonImmutable;

/**
 * The SINGLE decision core for a fact-based strategy (docs/smc-engine-clasic/23; todo — parity
 * guarantee). Both the backtester (T walks history) and the forward evaluator (T = newest closed bar)
 * drive the *same* `step()`, so for any bar T with identical facts and identical position state they
 * produce the identical decision. Backtest and Forward differ ONLY in where T comes from — this class
 * is where that shared truth lives.
 *
 * Cross-engine (docs/option-structure-engine/04): conditions are evaluated through the
 * CrossEngineConditionRouter, so ONE strategy may combine Price.* and Option.* conditions. A price-only
 * strategy (no `optionScope`, no `engine` tag on conditions) routes to the price evaluator identically
 * to before — the parity test proves it is byte-for-byte unchanged (Rule 18). Option conditions are
 * aligned to the bar's timestamp so cross-engine evaluation is look-ahead-free, preserving parity.
 *
 * State: `['pos' => ?array, 'cooldownUntil' => int, 'trades' => array]`. Pure w.r.t. the store
 * (facts are queried as-of the bar; no candle scanning, no look-ahead).
 */
final class StructureStrategyEvaluator
{
    public function __construct(private readonly CrossEngineConditionRouter $conditions) {}

    /** @return array{pos:?array,cooldownUntil:int,trades:array} */
    public static function initialState(): array
    {
        return ['pos' => null, 'cooldownUntil' => -1, 'trades' => []];
    }

    /**
     * Advance the run by exactly one bar. The one function backtest and forward both call.
     *
     * @param  array{pos:?array,cooldownUntil:int,trades:array}  $state
     * @param  array{index:int,open:float,high:float,low:float,close:float}  $bar
     * @return array{pos:?array,cooldownUntil:int,trades:array}
     */
    public function step(array $state, StructureStrategy $s, string $symbol, string $timeframe, array $bar): array
    {
        $i = $bar['index'];

        if ($state['pos'] !== null) {
            $exit = $this->decideExit($s, $state['pos'], $bar);
            if ($exit !== null) {
                $state['trades'][] = $this->closeTrade($state['pos'], $i, $exit['price'], $exit['r']);
                $state['pos'] = null;
                $state['cooldownUntil'] = $i + $s->cooldown;
            }

            return $state; // never enter and exit on the same bar
        }

        if ($i < $s->warmup || $i <= $state['cooldownUntil']) {
            return $state;
        }

        if ($this->decideEntry($s, $symbol, $timeframe, $i, $bar)) {
            $state['pos'] = $this->openPosition($s, $bar['close'], $i);
        }

        return $state;
    }

    /** All enabled conditions combined by the strategy's logic (ALL = AND, ANY = OR). */
    public function decideEntry(StructureStrategy $s, string $symbol, string $tf, int $i, array $bar): bool
    {
        $conds = $s->enabledEntry();
        if ($conds === []) {
            return false;
        }

        $priced = ['high' => $bar['high'], 'low' => $bar['low'], 'close' => $bar['close']];
        $any = $s->logic === 'any';

        // Only cross-engine strategies resolve a bar time + option scope; price-only leaves both null,
        // so the router routes exactly as the price evaluator did before (parity preserved).
        $scope = $s->optionScope !== null
            ? new OptionScope($s->optionScope['underlying'], $s->optionScope['series'] ?? null, $s->optionScope['cadence'])
            : null;
        $barTime = $scope !== null && isset($bar['ts']) ? CarbonImmutable::parse($bar['ts']) : null;

        foreach ($conds as $cond) {
            $holds = $this->conditions->holds($cond, $symbol, $tf, $i, $priced, $barTime, $scope);
            if ($any && $holds) {
                return true;
            }
            if (! $any && ! $holds) {
                return false;
            }
        }

        return ! $any;
    }

    /** @return array{entryIndex:int,entry:float,stop:float,target:float,risk:float} */
    public function openPosition(StructureStrategy $s, float $entry, int $i): array
    {
        $bull = $s->isBullish();
        $stop = $bull ? $entry * (1 - $s->stopPct / 100) : $entry * (1 + $s->stopPct / 100);
        $risk = abs($entry - $stop);
        $target = $bull ? $entry + $s->targetR * $risk : $entry - $s->targetR * $risk;

        return ['entryIndex' => $i, 'entry' => $entry, 'stop' => $stop, 'target' => $target, 'risk' => $risk];
    }

    /** @return array{reason:string,price:float,r:float}|null  stop is checked before target (conservative). */
    public function decideExit(StructureStrategy $s, array $pos, array $bar): ?array
    {
        $bull = $s->isBullish();
        if ($bull ? $bar['low'] <= $pos['stop'] : $bar['high'] >= $pos['stop']) {
            return ['reason' => 'stop', 'price' => $pos['stop'], 'r' => -1.0];
        }
        if ($bull ? $bar['high'] >= $pos['target'] : $bar['low'] <= $pos['target']) {
            return ['reason' => 'target', 'price' => $pos['target'], 'r' => $s->targetR];
        }

        return null;
    }

    public function closeTrade(array $pos, int $exitIndex, float $exitPrice, float $r): array
    {
        return [
            'entry_index' => $pos['entryIndex'], 'exit_index' => $exitIndex,
            'entry' => round($pos['entry'], 2), 'exit' => round($exitPrice, 2),
            'r' => round($r, 3), 'win' => $r > 0,
        ];
    }

    /** @param array<int,array<string,mixed>> $trades */
    public function stats(array $trades): array
    {
        $n = count($trades);
        if ($n === 0) {
            return ['trades' => 0, 'wins' => 0, 'win_rate' => 0.0, 'net_r' => 0.0, 'avg_r' => 0.0, 'profit_factor' => 0.0];
        }
        $wins = array_filter($trades, fn ($t) => $t['win']);
        $grossWin = array_sum(array_map(fn ($t) => max(0, $t['r']), $trades));
        $grossLoss = abs(array_sum(array_map(fn ($t) => min(0, $t['r']), $trades)));

        return [
            'trades' => $n,
            'wins' => count($wins),
            'win_rate' => round(count($wins) / $n * 100, 1),
            'net_r' => round($grossWin - $grossLoss, 2),
            'avg_r' => round(($grossWin - $grossLoss) / $n, 3),
            'profit_factor' => $grossLoss > 0 ? round($grossWin / $grossLoss, 2) : ($grossWin > 0 ? 99.0 : 0.0),
        ];
    }
}
