<?php

namespace App\Domain\MarketData\Structure\Strategy;

/**
 * Forward-test driver (docs/smc-engine-clasic/23; todo — Forward Test routing). Feeds bars ONE AT A
 * TIME as they close (T = newest closed bar), carrying state between bars, driving the *same*
 * StructureStrategyEvaluator::step() the backtester uses. That shared step is the parity guarantee:
 * for any bar T with identical facts, ForwardTest(T) makes the identical decision as Backtest(T).
 * It is NOT a new forward-testing system — only the evaluation driver differs; lifecycle, executions,
 * reporting and UI are the family-routed reuse of the Strategy Factory's Forward Test surface.
 *
 * The forward run never marks an open position to market — a live position stays open, reported
 * separately. Closed trades ARE the simulated executions.
 */
final class ForwardEvaluator
{
    public function __construct(private readonly StructureStrategyEvaluator $eval) {}

    /** Advance one newly-closed bar. The live path calls this per bar; state persists between calls. */
    public function advance(array $state, StructureStrategy $s, string $symbol, string $timeframe, array $bar): array
    {
        return $this->eval->step($state, $s, $symbol, $timeframe, $bar);
    }

    /**
     * Replay a bar range as if each closed live (incremental). Equivalent by construction to the
     * batch backtest over the same bars — proven by the parity test.
     *
     * @param  array<int,array{index:int,ts:string,open:float,high:float,low:float,close:float}>  $bars
     * @return array{executions:array<int,array<string,mixed>>,open:?array,stats:array<string,float|int>}
     */
    public function run(StructureStrategy $s, string $symbol, string $timeframe, array $bars): array
    {
        $state = StructureStrategyEvaluator::initialState();
        foreach ($bars as $bar) {
            $state = $this->advance($state, $s, $symbol, $timeframe, $bar); // one bar at a time
        }

        return [
            'executions' => $state['trades'],
            'open' => $state['pos'],
            'stats' => $this->eval->stats($state['trades']),
        ];
    }
}
