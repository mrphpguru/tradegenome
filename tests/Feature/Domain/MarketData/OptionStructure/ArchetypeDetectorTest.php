<?php

namespace Tests\Feature\Domain\MarketData\OptionStructure;

use App\Domain\MarketData\OptionStructure\Archetype\ArchetypeDetector;
use App\Domain\MarketData\OptionStructure\Emitters\EmitContext;
use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFactEdge;
use App\Domain\MarketData\OptionStructure\Store\OptionFactWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Layer 3 · Archetype (docs/option-structure-engine/01, 08 §5b). The existing MK-1 classifier is wrapped
 * UNCHANGED (Rule 22); its input is reconstructed from Primary Facts (Rule 20) — never PrimitiveBuilder,
 * never the raw chain. One immutable option.archetype fact, full provenance, no salience.
 */
class ArchetypeDetectorTest extends TestCase
{
    use RefreshDatabase;

    private function primary(string $type, ?array $priceRef, array $attributes): void
    {
        OptionStructureFact::create([
            'fact_id' => hash('sha256', $type.json_encode($priceRef).json_encode($attributes)),
            'fact_type' => $type, 'underlying' => 'NIFTY', 'series' => null, 'cadence' => 'oc5m',
            'formed_at_index' => 5, 'confirmed_at_index' => 5,
            'price_ref' => $priceRef, 'attributes' => $attributes, 'layer' => 1, 'detector' => 'primitive',
            'primitives_version' => '1', 'band_config_version' => '1', 'schema_version' => '1',
        ]);
    }

    private function seedFullBoard(): void
    {
        $lvl = fn ($p) => ['shape' => 'level', 'values' => ['price' => $p]];
        $this->primary('option.call_wall', $lvl(22400), ['oi' => 150000, 'intent' => 'defending', 'delta_oi_rel' => 0.12]);
        $this->primary('option.put_wall', $lvl(22000), ['oi' => 120000, 'intent' => 'neutral', 'delta_oi_rel' => 0.03]);
        $this->primary('option.band', ['shape' => 'zone', 'values' => ['top' => 22500, 'bottom' => 21900]], ['call_strikes' => 4, 'put_strikes' => 4, 'reason' => 'target']);
        $this->primary('option.concentration', null, ['call' => 0.62, 'put' => 0.55, 'clarity' => 0.62]);
        $this->primary('option.spot_position', $lvl(22150), ['spot_pos' => 0.4, 'out_of_band' => false]);
        $this->primary('option.gap', null, ['gap' => 400, 'moneyness' => 0.018, 'trend' => 'flat']);
        $this->primary('option.max_pain', $lvl(22100), ['distance' => 0.002]);
        $this->primary('option.pcr', null, ['pcr' => 0.85]);
        $this->primary('option.dte', null, ['dte' => 2]);
    }

    private function ctx(): EmitContext
    {
        return new EmitContext('NIFTY', null, 'oc5m', 5, '2026-07-05 10:25:00', '1', '1', '1');
    }

    public function test_emits_one_archetype_fact_with_full_provenance(): void
    {
        $this->seedFullBoard();

        $fact = app(ArchetypeDetector::class)->detect($this->ctx());
        $this->assertNotNull($fact);
        app(OptionFactWriter::class)->write([$fact]);

        $archetypes = OptionStructureFact::query()->where('fact_type', OptionFactType::Archetype->value)->get();
        $this->assertCount(1, $archetypes);                       // exactly one

        $a = $archetypes->first();
        $this->assertSame(3, $a->layer);
        $this->assertSame('archetype', $a->detector);
        $this->assertIsString($a->attributes['archetype_id']);
        $this->assertNotSame('', $a->attributes['archetype_id']);
        $this->assertArrayHasKey('classification_reason', $a->attributes);
        $this->assertArrayHasKey('registry_version', $a->attributes);
        $this->assertSame(5, $a->confirmed_at_index);

        // Complete provenance: derived_from → every primary fact the classifier's input was built from.
        $this->assertSame(9, OptionStructureFactEdge::query()->where('from_fact_id', $a->fact_id)->count());
        $this->assertArrayNotHasKey('salience', $a->attributes);  // no salience — Lens concern
    }

    public function test_classification_is_deterministic(): void
    {
        $this->seedFullBoard();
        $first = app(ArchetypeDetector::class)->detect($this->ctx());
        $second = app(ArchetypeDetector::class)->detect($this->ctx());

        $this->assertSame($first->factId, $second->factId);
        $this->assertSame($first->attributes['archetype_id'], $second->attributes['archetype_id']);
    }

    public function test_no_facts_no_archetype(): void
    {
        $this->assertNull(app(ArchetypeDetector::class)->detect($this->ctx()));
    }

    public function test_rule_22_classifier_wraps_mk1_and_never_touches_primitivebuilder_or_chain(): void
    {
        $src = file_get_contents((new \ReflectionClass(ArchetypeDetector::class))->getFileName());
        preg_match_all('/^use (.+);/m', $src, $m);
        $imports = implode("\n", $m[1] ?? []);

        $this->assertStringContainsString('ArchetypeClassifier', $imports);   // wraps the MK-1 classifier
        $this->assertStringContainsString('OptionStructureFact', $imports);   // reads facts
        $this->assertStringNotContainsString('PrimitiveBuilder', $imports);   // Rule 22: no calculator
        $this->assertStringNotContainsString('OptionChainCapture', $imports); // Rule 22: no raw chain
    }
}
