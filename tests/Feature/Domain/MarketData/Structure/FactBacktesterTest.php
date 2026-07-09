<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Strategy\FactBacktester;
use App\Domain\MarketData\Structure\Strategy\StructureStrategy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The payoff (docs/smc-engine-clasic/20, 23): a strategy built from stored facts backtests with zero
 * candle scanning. A bullish BOS + a live bullish FVG (both facts) trigger a long that reaches target.
 */
class FactBacktesterTest extends TestCase
{
    use RefreshDatabase;

    private function fact(string $type, string $dir, int $formed, int $confirmed, array $priceValues): void
    {
        StructureFact::create([
            'fact_id' => hash('sha256', $type.$dir.$formed), 'fact_type' => $type,
            'symbol' => 'NIFTY', 'timeframe' => 'm5', 'formed_at_index' => $formed, 'confirmed_at_index' => $confirmed,
            'direction' => $dir,
            'price_ref' => ['shape' => count($priceValues) === 1 ? 'level' : 'zone', 'values' => $priceValues],
            'attributes' => [], 'layer' => 2, 'detector' => 't', 'detector_version' => '1', 'params_version' => '1', 'schema_version' => '1',
        ]);
    }

    public function test_a_fact_built_strategy_backtests_and_reaches_target(): void
    {
        // Facts: a bullish BOS confirmed at bar 5 (→ trend up) and a live bullish FVG confirmed at 5.
        $this->fact('structure.bos', 'bullish', 5, 5, ['price' => 99.0]);
        $this->fact('imbalance.fvg', 'bullish', 4, 5, ['top' => 99.5, 'bottom' => 99.0]);

        // Price path: enter at bar 5 close 100 (stop 99.6, target 100.8), target hit at bar 7.
        $rows = [
            [100, 100.0, 99.9], [100, 100.0, 99.9], [100, 100.0, 99.9], [100, 100.0, 99.9], [100, 100.0, 99.9],
            [100.0, 100.0, 99.95],   // 5 entry
            [100.3, 100.6, 99.95],   // 6 hold
            [100.9, 101.1, 100.2],   // 7 target hit (high ≥ 100.8)
        ];
        $bars = [];
        foreach ($rows as $i => [$c, $h, $l]) {
            $bars[] = ['index' => $i, 'ts' => (string) $i, 'open' => $c, 'high' => $h, 'low' => $l, 'close' => $c];
        }

        $strategy = new StructureStrategy(
            name: 'test', direction: 'bullish',
            entry: [
                ['type' => 'bos', 'dir' => 'bullish', 'lookback' => 4],
                ['type' => 'fvg_live', 'dir' => 'bullish', 'lookback' => 4],
                ['type' => 'trend', 'dir' => 'bullish'],
            ],
            stopPct: 0.4, targetR: 2.0, warmup: 0,
        );

        $result = app(FactBacktester::class)->run($strategy, 'NIFTY', 'm5', $bars);

        $this->assertCount(1, $result['trades']);
        $this->assertTrue($result['trades'][0]['win']);
        $this->assertSame(5, $result['trades'][0]['entry_index']);
        $this->assertSame(7, $result['trades'][0]['exit_index']);
        $this->assertEqualsWithDelta(2.0, $result['trades'][0]['r'], 0.001);
        $this->assertSame(100.0, $result['stats']['win_rate']);
    }

    public function test_no_facts_no_trades(): void
    {
        $bars = [];
        for ($i = 0; $i < 10; $i++) {
            $bars[] = ['index' => $i, 'ts' => (string) $i, 'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100];
        }
        $strategy = new StructureStrategy('empty', 'bullish', [['type' => 'bos', 'dir' => 'bullish', 'lookback' => 4]], warmup: 0);

        $this->assertSame(0, app(FactBacktester::class)->run($strategy, 'NIFTY', 'm5', $bars)['stats']['trades']);
    }
}
