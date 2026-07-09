<?php

namespace Tests\Feature\Domain\MarketData\CrossEngine;

use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Strategy\FactBacktester;
use App\Domain\MarketData\Structure\Strategy\ForwardEvaluator;
use App\Domain\MarketData\Structure\Strategy\StructureStrategy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The parity guarantee EXTENDED across engines (docs/option-structure-engine/04). A single strategy
 * combining Price.* AND Option.* conditions must make the identical decision in the batch Backtest and
 * the incremental Forward Test — because both drive the same StructureStrategyEvaluator::step(), and
 * option conditions are aligned to the bar's timestamp (no cross-engine look-ahead). If this fails, a
 * driver has diverged: it is a bug.
 */
class CrossEngineParityTest extends TestCase
{
    use RefreshDatabase;

    private function priceFact(string $type, string $dir, int $formed, int $confirmed, array $values): void
    {
        StructureFact::create([
            'fact_id' => hash('sha256', $type.$dir.$formed), 'fact_type' => $type,
            'symbol' => 'NIFTY', 'timeframe' => 'm5', 'formed_at_index' => $formed, 'confirmed_at_index' => $confirmed,
            'direction' => $dir, 'price_ref' => ['shape' => count($values) === 1 ? 'level' : 'zone', 'values' => $values],
            'attributes' => [], 'layer' => 2, 'detector' => 't', 'detector_version' => '1', 'params_version' => '1', 'schema_version' => '1',
        ]);
    }

    private function optionArchetype(int $capture, string $ts, string $id): void
    {
        OptionStructureFact::create([
            'fact_id' => hash('sha256', 'arch'.$capture), 'fact_type' => 'option.archetype',
            'underlying' => 'NIFTY', 'series' => null, 'cadence' => 'oc5m',
            'formed_at_index' => $capture, 'confirmed_at_index' => $capture, 'formed_at_ts' => $ts, 'confirmed_at_ts' => $ts,
            'price_ref' => null, 'attributes' => ['archetype_id' => $id], 'layer' => 3, 'detector' => 'archetype',
            'primitives_version' => '1', 'band_config_version' => '1', 'schema_version' => '1',
        ]);
    }

    /** @return array{0:StructureStrategy,1:array} a cross-engine strategy + bars producing a win and a loss */
    private function scenario(): array
    {
        // Price: two bullish BOS setups (entry at bars 5 and 20).
        $this->priceFact('structure.bos', 'bullish', 5, 5, ['price' => 99.0]);
        $this->priceFact('structure.bos', 'bullish', 20, 20, ['price' => 99.0]);
        // Option: an 'at_support' archetype known before the session — aligns to every bar.
        $this->optionArchetype(0, '2026-06-12 09:55:00', 'at_support');

        $rows = array_fill(0, 30, [100.0, 100.05, 99.98]);
        $rows[5] = [100.0, 100.0, 99.95];    // entry #1
        $rows[7] = [100.9, 101.1, 100.2];    // target hit (win; target = 100.8)
        $rows[20] = [100.0, 100.0, 99.95];   // entry #2
        $rows[22] = [99.4, 100.0, 99.3];     // stop hit (loss; stop = 99.6)

        $base = CarbonImmutable::parse('2026-06-12 10:00:00');
        $bars = [];
        foreach ($rows as $i => [$c, $h, $l]) {
            $bars[] = ['index' => $i, 'ts' => $base->addMinutes($i)->toDateTimeString(), 'open' => $c, 'high' => $h, 'low' => $l, 'close' => $c];
        }

        $strategy = new StructureStrategy(
            name: 'cross-engine parity', direction: 'bullish',
            entry: [
                ['type' => 'bos', 'engine' => 'price', 'dir' => 'bullish', 'lookback' => 4],
                ['type' => 'archetype_is', 'engine' => 'option', 'archetype' => 'at_support'],
            ],
            stopPct: 0.4, targetR: 2.0, warmup: 0, cooldown: 2,
            optionScope: ['underlying' => 'NIFTY', 'series' => null, 'cadence' => 'oc5m'],
        );

        return [$strategy, $bars];
    }

    public function test_cross_engine_backtest_equals_forward(): void
    {
        [$strategy, $bars] = $this->scenario();

        $backtest = app(FactBacktester::class)->run($strategy, 'NIFTY', 'm5', $bars);
        $forward = app(ForwardEvaluator::class)->run($strategy, 'NIFTY', 'm5', $bars);

        // The cross-engine strategy actually traded (both engines' conditions held).
        $this->assertNotEmpty($backtest['trades']);
        $this->assertCount(2, $backtest['trades']);

        // Backtest ≡ Forward across engines — byte-for-byte.
        $this->assertSame($backtest['trades'], $forward['executions']);
        $this->assertSame($backtest['stats'], $forward['stats']);
    }

    public function test_removing_the_option_fact_changes_the_outcome(): void
    {
        // Proves the Option condition is genuinely load-bearing (not a no-op): with no archetype fact,
        // the ALL-logic entry never fires, so there are no trades.
        [$strategy, $bars] = $this->scenario();
        OptionStructureFact::query()->delete();

        $backtest = app(FactBacktester::class)->run($strategy, 'NIFTY', 'm5', $bars);
        $this->assertEmpty($backtest['trades']);
    }
}
