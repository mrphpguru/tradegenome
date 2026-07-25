<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Query\PriceStructureReadModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PD-1 · TG-PS-002 · Bias. The higher-timeframe agreement (d1/h4/h1) as one statement; m15 is a
 * refinement, not a vote. Bullish → favors Demand, bearish → favors Supply, split → Mixed.
 */
class BiasTest extends TestCase
{
    use RefreshDatabase;

    private function breakOn(string $tf, string $direction): void
    {
        StructureFact::create([
            'fact_id' => 'bos-'.$tf, 'fact_type' => 'structure.bos', 'symbol' => 'TBIAS', 'timeframe' => $tf,
            'formed_at_index' => 1, 'formed_at_ts' => CarbonImmutable::parse('2026-07-22 05:00:00'),
            'confirmed_at_index' => 1, 'direction' => $direction,
            'price_ref' => ['shape' => 'level', 'values' => ['price' => 100]], 'attributes' => [],
            'layer' => 1, 'detector' => 'test', 'detector_version' => 'v1', 'params_version' => 'v1',
            'schema_version' => 'v1',
        ]);
    }

    public function test_majority_bullish_favors_demand(): void
    {
        $this->breakOn('d1', 'bullish');
        $this->breakOn('h4', 'bullish');
        $this->breakOn('h1', 'bearish');
        $this->breakOn('m15', 'bullish'); // m15 is NOT a higher timeframe — excluded from alignment

        $bias = app(PriceStructureReadModel::class)->for('TBIAS')->bias;

        $this->assertSame('Bullish', $bias->label);
        $this->assertSame('2 of 3 timeframes', $bias->detail);
        $this->assertSame('Demand', $bias->favors);
    }

    public function test_all_agreeing_bearish_favors_supply(): void
    {
        foreach (['d1', 'h4', 'h1'] as $tf) {
            $this->breakOn($tf, 'bearish');
        }

        $bias = app(PriceStructureReadModel::class)->for('TBIAS')->bias;

        $this->assertSame('Bearish', $bias->label);
        $this->assertSame('3 of 3 timeframes', $bias->detail);
        $this->assertSame('Supply', $bias->favors);
    }

    public function test_conflict_reads_mixed_and_favors_neither(): void
    {
        $this->breakOn('d1', 'bullish');
        $this->breakOn('h4', 'bearish'); // 1 up, 1 down, h1 silent → no majority

        $bias = app(PriceStructureReadModel::class)->for('TBIAS')->bias;

        $this->assertSame('Mixed', $bias->label);
        $this->assertNull($bias->favors);
    }

    public function test_null_when_no_timeframe_break_exists(): void
    {
        // A swing (not a break) exists but no BOS/CHoCH — bias has nothing to read yet.
        StructureFact::create([
            'fact_id' => 'sw', 'fact_type' => 'swing.high', 'symbol' => 'TBIAS', 'timeframe' => 'h1',
            'formed_at_index' => 1, 'formed_at_ts' => CarbonImmutable::parse('2026-07-22 05:00:00'),
            'confirmed_at_index' => 1, 'direction' => 'neutral',
            'price_ref' => ['shape' => 'level', 'values' => ['price' => 100]], 'attributes' => [],
            'layer' => 1, 'detector' => 'test', 'detector_version' => 'v1', 'params_version' => 'v1',
            'schema_version' => 'v1',
        ]);

        $bias = app(PriceStructureReadModel::class)->for('TBIAS')->bias;

        $this->assertNull($bias);
    }
}
