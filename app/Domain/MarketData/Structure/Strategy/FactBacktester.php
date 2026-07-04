<?php

namespace App\Domain\MarketData\Structure\Strategy;

/**
 * Backtests a StructureStrategy over a bar range using STORED FACTS for every entry decision
 * (docs/smc-engine-clasic/23). The strategy scans no candles — entries come from as-of-T fact queries
 * (StructureConditionEvaluator); candle OHLC is used only to simulate fills and stop/target. One
 * position at a time; look-ahead-free by construction (conditions read confirmed_at ≤ bar).
 *
 * @return array{trades:array<int,array<string,mixed>>,stats:array<string,float|int>}
 */
final class FactBacktester
{
    public function __construct(private readonly StructureConditionEvaluator $eval) {}

    /**
     * @param  array<int,array{index:int,ts:string,open:float,high:float,low:float,close:float}>  $bars
     */
    public function run(StructureStrategy $s, string $symbol, string $timeframe, array $bars): array
    {
        $bull = $s->isBullish();
        $trades = [];
        $pos = null; // ['entryIndex','entry','stop','target','risk']
        $cooldownUntil = -1;

        foreach ($bars as $bar) {
            $i = $bar['index'];

            if ($pos !== null) {
                // Exit check — stop before target if both touched in one bar (conservative).
                $hitStop = $bull ? $bar['low'] <= $pos['stop'] : $bar['high'] >= $pos['stop'];
                $hitTarget = $bull ? $bar['high'] >= $pos['target'] : $bar['low'] <= $pos['target'];

                if ($hitStop) {
                    $trades[] = $this->close($pos, $i, $pos['stop'], -1.0);
                    $pos = null;
                    $cooldownUntil = $i + $s->cooldown;
                } elseif ($hitTarget) {
                    $trades[] = $this->close($pos, $i, $pos['target'], $s->targetR);
                    $pos = null;
                    $cooldownUntil = $i + $s->cooldown;
                }

                continue; // no same-bar re-entry
            }

            if ($i < $s->warmup || $i <= $cooldownUntil) {
                continue;
            }

            if ($this->entrySignal($s, $symbol, $timeframe, $i, $bar)) {
                $entry = $bar['close'];
                $stop = $bull ? $entry * (1 - $s->stopPct / 100) : $entry * (1 + $s->stopPct / 100);
                $risk = abs($entry - $stop);
                $target = $bull ? $entry + $s->targetR * $risk : $entry - $s->targetR * $risk;
                $pos = ['entryIndex' => $i, 'entry' => $entry, 'stop' => $stop, 'target' => $target, 'risk' => $risk];
            }
        }

        // Close any open position mark-to-market at the last bar.
        if ($pos !== null && $bars !== []) {
            $last = end($bars);
            $r = $pos['risk'] > 0 ? ($bull ? ($last['close'] - $pos['entry']) : ($pos['entry'] - $last['close'])) / $pos['risk'] : 0.0;
            $trades[] = $this->close($pos, $last['index'], $last['close'], round($r, 3));
        }

        return ['trades' => $trades, 'stats' => $this->stats($trades)];
    }

    private function entrySignal(StructureStrategy $s, string $symbol, string $tf, int $i, array $bar): bool
    {
        $conds = $s->enabledEntry();
        if ($conds === []) {
            return false; // an empty condition set never trades
        }

        $priced = ['high' => $bar['high'], 'low' => $bar['low'], 'close' => $bar['close']];
        $any = $s->logic === 'any';

        foreach ($conds as $cond) {
            $holds = $this->eval->holds($cond, $symbol, $tf, $i, $priced);
            if ($any && $holds) {
                return true;   // OR: first true wins
            }
            if (! $any && ! $holds) {
                return false;  // AND: first false fails
            }
        }

        return ! $any; // AND: all held → true; OR: none held → false
    }

    private function close(array $pos, int $exitIndex, float $exitPrice, float $r): array
    {
        return [
            'entry_index' => $pos['entryIndex'], 'exit_index' => $exitIndex,
            'entry' => round($pos['entry'], 2), 'exit' => round($exitPrice, 2),
            'r' => round($r, 3), 'win' => $r > 0,
        ];
    }

    /** @param array<int,array<string,mixed>> $trades */
    private function stats(array $trades): array
    {
        $n = count($trades);
        if ($n === 0) {
            return ['trades' => 0, 'wins' => 0, 'win_rate' => 0.0, 'net_r' => 0.0, 'avg_r' => 0.0, 'profit_factor' => 0.0];
        }
        $wins = array_filter($trades, fn ($t) => $t['win']);
        $grossWin = array_sum(array_map(fn ($t) => max(0, $t['r']), $trades));
        $grossLoss = abs(array_sum(array_map(fn ($t) => min(0, $t['r']), $trades)));
        $netR = $grossWin - $grossLoss;

        return [
            'trades' => $n,
            'wins' => count($wins),
            'win_rate' => round(count($wins) / $n * 100, 1),
            'net_r' => round($netR, 2),
            'avg_r' => round($netR / $n, 3),
            'profit_factor' => $grossLoss > 0 ? round($grossWin / $grossLoss, 2) : ($grossWin > 0 ? 99.0 : 0.0),
        ];
    }
}
