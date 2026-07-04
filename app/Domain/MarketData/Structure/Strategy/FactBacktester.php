<?php

namespace App\Domain\MarketData\Structure\Strategy;

/**
 * Backtest driver (docs/smc-engine-clasic/23). Walks historical bars, driving the shared
 * StructureStrategyEvaluator::step() — so the entry/exit decision at every bar is the identical one
 * the forward evaluator makes. T walks history here; that is the ONLY difference from Forward Test.
 * Uses stored facts for every decision — zero candle scanning.
 *
 * @return array{trades:array<int,array<string,mixed>>,open:?array,stats:array<string,float|int>}
 */
final class FactBacktester
{
    public function __construct(private readonly StructureStrategyEvaluator $eval) {}

    /**
     * @param  array<int,array{index:int,ts:string,open:float,high:float,low:float,close:float}>  $bars
     */
    public function run(StructureStrategy $s, string $symbol, string $timeframe, array $bars): array
    {
        $state = StructureStrategyEvaluator::initialState();
        foreach ($bars as $bar) {
            $state = $this->eval->step($state, $s, $symbol, $timeframe, $bar);
        }

        return [
            'trades' => $state['trades'],
            'open' => $state['pos'],
            'stats' => $this->eval->stats($state['trades']),
        ];
    }
}
