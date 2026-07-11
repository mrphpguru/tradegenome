<?php

namespace Tests\Feature\Domain\MarketData\OptionStructure;

use App\Domain\MarketData\OptionStructure\Conditions\OptionConditionEvaluator;
use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Layer 6 · Option Conditions (docs/option-structure-engine/FACT_CATALOG). Declarative predicates over
 * immutable facts, as-of a capture — no chain, no IV, no look-ahead.
 */
class OptionConditionEvaluatorTest extends TestCase
{
    use RefreshDatabase;

    private function fact(OptionFactType $type, int $index, ?string $direction, array $attrs): void
    {
        OptionStructureFact::create([
            'fact_id' => hash('sha256', $type->value.$index.$direction.json_encode($attrs)),
            'fact_type' => $type->value, 'underlying' => 'NIFTY', 'series' => null, 'cadence' => 'oc5m',
            'formed_at_index' => $index, 'confirmed_at_index' => $index, 'direction' => $direction,
            'price_ref' => null, 'attributes' => $attrs, 'layer' => $type->layer(), 'detector' => $type->detector(),
            'primitives_version' => '1', 'band_config_version' => '1', 'schema_version' => '1',
        ]);
    }

    private function holds(array $cond, int $asOf): bool
    {
        return app(OptionConditionEvaluator::class)->holds($cond, 'NIFTY', null, 'oc5m', $asOf);
    }

    public function test_conditions_read_facts_as_of_a_capture(): void
    {
        $this->fact(OptionFactType::Archetype, 3, null, ['archetype_id' => 'at_support']);
        $this->fact(OptionFactType::SpotCross, 3, 'bullish', ['wall' => 'call', 'way' => 'above']);
        $this->fact(OptionFactType::Pcr, 3, null, ['pcr' => 1.2]);
        $this->fact(OptionFactType::SpotPosition, 3, null, ['spot_pos' => 0.5, 'out_of_band' => true]);

        $this->assertTrue($this->holds(['type' => 'archetype_is', 'archetype' => 'at_support'], 3));
        $this->assertFalse($this->holds(['type' => 'archetype_is', 'archetype' => 'diffuse'], 3));
        $this->assertTrue($this->holds(['type' => 'spot_crossed', 'direction' => 'bullish'], 3));
        $this->assertFalse($this->holds(['type' => 'spot_crossed', 'direction' => 'bearish'], 3));
        $this->assertFalse($this->holds(['type' => 'wall_migrated', 'moved' => 'up'], 3));
        $this->assertTrue($this->holds(['type' => 'pcr_above', 'value' => 1.0], 3));
        $this->assertFalse($this->holds(['type' => 'pcr_below', 'value' => 1.0], 3));
        $this->assertTrue($this->holds(['type' => 'spot_out_of_band'], 3));
    }

    public function test_no_look_ahead_future_facts_are_invisible(): void
    {
        $this->fact(OptionFactType::Archetype, 3, null, ['archetype_id' => 'at_support']);
        $this->fact(OptionFactType::Archetype, 5, null, ['archetype_id' => 'expansion']); // future

        // As of capture 3, the classification is still at_support — the capture-5 fact is invisible.
        $this->assertTrue($this->holds(['type' => 'archetype_is', 'archetype' => 'at_support'], 3));
        $this->assertFalse($this->holds(['type' => 'archetype_is', 'archetype' => 'expansion'], 3));
        // As of capture 5 it has moved on.
        $this->assertTrue($this->holds(['type' => 'archetype_is', 'archetype' => 'expansion'], 5));
    }

    public function test_spot_cross_is_an_event_at_its_capture_not_a_lingering_state(): void
    {
        $this->fact(OptionFactType::SpotCross, 3, 'bullish', ['wall' => 'call']);

        $this->assertTrue($this->holds(['type' => 'spot_crossed', 'direction' => 'bullish'], 3));
        $this->assertFalse($this->holds(['type' => 'spot_crossed', 'direction' => 'bullish'], 4)); // event, not state
    }

    public function test_explain_surfaces_observed_values_and_never_diverges_from_holds(): void
    {
        $this->fact(OptionFactType::Archetype, 3, null, ['archetype_id' => 'at_support']);
        $this->fact(OptionFactType::Pcr, 3, null, ['pcr' => 1.2]);

        $evaluator = app(OptionConditionEvaluator::class);

        // Observed archetype is named in the evidence, whether or not the rule is met.
        $matched = $evaluator->explain(['type' => 'archetype_is', 'archetype' => 'at_support'], 'NIFTY', null, 'oc5m', 3);
        $this->assertSame('met', $matched->status);
        $this->assertStringContainsString('at_support', $matched->detail);

        // An unmet PCR threshold reports the actual value AND the gap to the trigger (the proximity chip).
        $pcr = $evaluator->explain(['type' => 'pcr_below', 'value' => 1.0], 'NIFTY', null, 'oc5m', 3);
        $this->assertSame('unmet', $pcr->status);
        $this->assertStringContainsString('1.20', $pcr->detail);
        $this->assertEqualsWithDelta(0.2, $pcr->distance, 0.0001);

        // Invariant: explain()'s met/unmet is exactly what holds() answers at the same capture.
        foreach ([
            ['type' => 'archetype_is', 'archetype' => 'at_support'],
            ['type' => 'archetype_is', 'archetype' => 'diffuse'],
            ['type' => 'pcr_above', 'value' => 1.0],
            ['type' => 'pcr_below', 'value' => 1.0],
        ] as $cond) {
            $expected = $this->holds($cond, 3) ? 'met' : 'unmet';
            $this->assertSame($expected, $evaluator->explain($cond, 'NIFTY', null, 'oc5m', 3)->status);
        }
    }
}
