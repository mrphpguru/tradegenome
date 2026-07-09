<?php

namespace Tests\Feature\Domain\MarketData\CrossEngine;

use App\Domain\MarketData\CrossEngine\CrossEngineConditionRouter;
use App\Domain\MarketData\CrossEngine\OptionScope;
use App\Domain\MarketData\CrossEngine\TemporalAligner;
use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use App\Domain\MarketData\Structure\Models\StructureFact;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The moat (docs/option-structure-engine/04): ONE strategy combining Price.* AND Option.* conditions on
 * the shared fact model, with the option-capture clock aligned to the price-bar clock so there is no
 * cross-engine look-ahead. Both engines federate through the router; neither calls the other (Rule 10).
 */
class CrossEngineConditionRouterTest extends TestCase
{
    use RefreshDatabase;

    private function priceBos(int $index, string $dir): void
    {
        StructureFact::create([
            'fact_id' => hash('sha256', 'bos'.$index.$dir), 'fact_type' => 'structure.bos',
            'symbol' => 'NIFTY', 'timeframe' => 'm5', 'formed_at_index' => $index, 'confirmed_at_index' => $index,
            'direction' => $dir, 'price_ref' => ['shape' => 'level', 'values' => ['price' => 22100]], 'attributes' => [],
            'layer' => 2, 'detector' => 'structure', 'detector_version' => '1', 'params_version' => '1', 'schema_version' => '1',
        ]);
    }

    private function optionFact(OptionFactType $type, int $index, string $ts, ?string $direction, array $attrs): void
    {
        OptionStructureFact::create([
            'fact_id' => hash('sha256', $type->value.$index), 'fact_type' => $type->value,
            'underlying' => 'NIFTY', 'series' => null, 'cadence' => 'oc5m',
            'formed_at_index' => $index, 'confirmed_at_index' => $index,
            'formed_at_ts' => $ts, 'confirmed_at_ts' => $ts, 'direction' => $direction,
            'price_ref' => null, 'attributes' => $attrs, 'layer' => $type->layer(), 'detector' => $type->detector(),
            'primitives_version' => '1', 'band_config_version' => '1', 'schema_version' => '1',
        ]);
    }

    private function router(): CrossEngineConditionRouter
    {
        return app(CrossEngineConditionRouter::class);
    }

    private array $bar = ['high' => 22150.0, 'low' => 22050.0, 'close' => 22120.0];

    public function test_price_and_option_conditions_combine_in_one_evaluation(): void
    {
        $this->priceBos(10, 'bullish');
        $this->optionFact(OptionFactType::SpotCross, 4, '2026-06-12 10:20:00', 'bullish', ['wall' => 'call']);

        $barTime = CarbonImmutable::parse('2026-06-12 10:22:00');
        $scope = new OptionScope('NIFTY', null, 'oc5m');

        $price = $this->router()->holds(['engine' => 'price', 'type' => 'bos', 'dir' => 'bullish', 'lookback' => 10], 'NIFTY', 'm5', 10, $this->bar, $barTime, $scope);
        $option = $this->router()->holds(['engine' => 'option', 'type' => 'spot_crossed', 'direction' => 'bullish'], 'NIFTY', 'm5', 10, $this->bar, $barTime, $scope);

        // Price.BOS(bull) AND Option.SpotCross(bull) — both hold at this bar. The moat.
        $this->assertTrue($price);
        $this->assertTrue($option);
    }

    public function test_temporal_alignment_prevents_cross_engine_look_ahead(): void
    {
        // A spot cross exists, but only at a capture CONFIRMED after the bar's time.
        $this->optionFact(OptionFactType::SpotPosition, 3, '2026-06-12 10:15:00', null, ['spot_pos' => 0.5, 'out_of_band' => false]);
        $this->optionFact(OptionFactType::SpotCross, 6, '2026-06-12 10:35:00', 'bullish', ['wall' => 'call']);

        $barTime = CarbonImmutable::parse('2026-06-12 10:22:00');
        $scope = new OptionScope('NIFTY', null, 'oc5m');

        // Aligns to capture 3 (10:15 ≤ 10:22); the 10:35 cross is invisible → condition false.
        $this->assertSame(3, app(TemporalAligner::class)->alignedCaptureIndex('NIFTY', null, 'oc5m', $barTime));
        $this->assertFalse($this->router()->holds(['engine' => 'option', 'type' => 'spot_crossed', 'direction' => 'bullish'], 'NIFTY', 'm5', 10, $this->bar, $barTime, $scope));
    }

    public function test_no_option_facts_yet_means_option_conditions_are_false(): void
    {
        $barTime = CarbonImmutable::parse('2026-06-12 10:22:00');
        $scope = new OptionScope('NIFTY', null, 'oc5m');

        $this->assertNull(app(TemporalAligner::class)->alignedCaptureIndex('NIFTY', null, 'oc5m', $barTime));
        $this->assertFalse($this->router()->holds(['engine' => 'option', 'type' => 'archetype_is', 'archetype' => 'at_support'], 'NIFTY', 'm5', 10, $this->bar, $barTime, $scope));
    }
}
