<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Strategy\FactBacktester;
use App\Domain\MarketData\Structure\Strategy\ForwardEvaluator;
use App\Domain\MarketData\Structure\Strategy\StructureStrategy;
use App\Domain\MarketData\Structure\Strategy\StructureStrategyEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The parity guarantee (docs/smc-engine-clasic/23; todo — "that one test protects the integrity of
 * the whole platform"). For any bar T, given identical facts, the batch Backtest and the incremental
 * Forward Test must make the IDENTICAL decision — because both drive the same
 * StructureStrategyEvaluator::step(). If this ever fails, a driver has diverged: it is a bug.
 */
class BacktestForwardParityTest extends TestCase
{
    use RefreshDatabase;

    private function fact(string $type, string $dir, int $formed, int $confirmed, array $values): void
    {
        StructureFact::create([
            'fact_id' => hash('sha256', $type.$dir.$formed), 'fact_type' => $type,
            'symbol' => 'NIFTY', 'timeframe' => 'm5', 'formed_at_index' => $formed, 'confirmed_at_index' => $confirmed,
            'direction' => $dir, 'price_ref' => ['shape' => count($values) === 1 ? 'level' : 'zone', 'values' => $values],
            'attributes' => [], 'layer' => 2, 'detector' => 't', 'detector_version' => '1', 'params_version' => '1', 'schema_version' => '1',
        ]);
    }

    /** @return array{0:StructureStrategy,1:array} strategy + bars that produce a win and a loss */
    private function scenario(): array
    {
        // Two bullish setups: one reaches target, one hits stop.
        $this->fact('structure.bos', 'bullish', 5, 5, ['price' => 99.0]);
        $this->fact('imbalance.fvg', 'bullish', 4, 5, ['top' => 99.5, 'bottom' => 99.0]);
        $this->fact('structure.bos', 'bullish', 20, 20, ['price' => 99.0]);
        $this->fact('imbalance.fvg', 'bullish', 19, 20, ['top' => 99.5, 'bottom' => 99.0]);

        $rows = array_fill(0, 30, [100.0, 100.05, 99.98]); // default flat
        $rows[5] = [100.0, 100.0, 99.95];    // entry #1
        $rows[7] = [100.9, 101.1, 100.2];    // target hit (win)
        $rows[20] = [100.0, 100.0, 99.95];   // entry #2
        $rows[22] = [99.4, 100.0, 99.3];     // stop hit (loss; stop = 99.6)

        $bars = [];
        foreach ($rows as $i => [$c, $h, $l]) {
            $bars[] = ['index' => $i, 'ts' => (string) $i, 'open' => $c, 'high' => $h, 'low' => $l, 'close' => $c];
        }

        $strategy = new StructureStrategy(
            name: 'parity', direction: 'bullish',
            entry: [
                ['type' => 'bos', 'dir' => 'bullish', 'lookback' => 4],
                ['type' => 'fvg_live', 'dir' => 'bullish', 'lookback' => 4],
            ],
            stopPct: 0.4, targetR: 2.0, warmup: 0, cooldown: 2,
        );

        return [$strategy, $bars];
    }

    public function test_backtest_and_forward_produce_identical_decisions(): void
    {
        [$strategy, $bars] = $this->scenario();

        $batch = app(FactBacktester::class)->run($strategy, 'NIFTY', 'm5', $bars);

        // Forward: feed bars one at a time, exactly as they would close live.
        $eval = app(ForwardEvaluator::class);
        $state = StructureStrategyEvaluator::initialState();
        foreach ($bars as $bar) {
            $state = $eval->advance($state, $strategy, 'NIFTY', 'm5', $bar);
        }

        // The scenario produces a win and a loss — a non-trivial decision stream.
        $this->assertCount(2, $batch['trades']);
        $this->assertTrue($batch['trades'][0]['win']);
        $this->assertFalse($batch['trades'][1]['win']);

        // Parity: identical closed executions from both drivers, bar-for-bar.
        $this->assertSame($batch['trades'], $state['trades']);
    }

    public function test_forward_run_matches_the_batch_backtest(): void
    {
        [$strategy, $bars] = $this->scenario();

        $batch = app(FactBacktester::class)->run($strategy, 'NIFTY', 'm5', $bars);
        $forward = app(ForwardEvaluator::class)->run($strategy, 'NIFTY', 'm5', $bars);

        $this->assertSame($batch['trades'], $forward['executions']);
        $this->assertSame($batch['stats'], $forward['stats']);
    }
}
