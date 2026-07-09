<?php

namespace Tests\Feature\Domain\MarketData\OptionStructure;

use App\Domain\MarketData\OptionStructure\Dynamics\DynamicsDetector;
use App\Domain\MarketData\OptionStructure\Emitters\EmitContext;
use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFactEdge;
use App\Domain\MarketData\OptionStructure\Store\OptionFactWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Layer 2 · Dynamics (docs/option-structure-engine/01, 08 §5b). State transitions (wall migration,
 * spot cross) derived ONLY from immutable Primary Facts (Rule 20), never from PrimitiveBuilder or the
 * raw chain (Rule 21). Every dynamics fact traces to the primary facts it read via graph edges.
 */
class DynamicsDetectorTest extends TestCase
{
    use RefreshDatabase;

    private function primary(int $index, OptionFactType $type, float $price): void
    {
        OptionStructureFact::create([
            'fact_id' => hash('sha256', $type->value.$index.$price),
            'fact_type' => $type->value, 'underlying' => 'NIFTY', 'series' => null, 'cadence' => 'oc5m',
            'formed_at_index' => $index, 'confirmed_at_index' => $index,
            'price_ref' => ['shape' => 'level', 'values' => ['price' => $price]],
            'attributes' => [], 'layer' => 1, 'detector' => 'primitive',
            'primitives_version' => '1', 'band_config_version' => '1', 'schema_version' => '1',
        ]);
    }

    private function ctx(): EmitContext
    {
        return new EmitContext('NIFTY', null, 'oc5m', 1, '2026-07-05 10:00:00', '1', '1', '1');
    }

    public function test_detects_wall_migration_and_spot_cross_from_primary_facts(): void
    {
        // Capture 0 → 1: call wall migrates 22200→22400, and spot (22150→22450) crosses above it.
        $this->primary(0, OptionFactType::CallWall, 22200);
        $this->primary(0, OptionFactType::PutWall, 22000);
        $this->primary(0, OptionFactType::SpotPosition, 22150);
        $this->primary(1, OptionFactType::CallWall, 22400);
        $this->primary(1, OptionFactType::PutWall, 22000);
        $this->primary(1, OptionFactType::SpotPosition, 22450);

        $facts = app(DynamicsDetector::class)->detect($this->ctx());
        app(OptionFactWriter::class)->write($facts);

        $migration = OptionStructureFact::query()->where('fact_type', OptionFactType::WallMigration->value)->first();
        $cross = OptionStructureFact::query()->where('fact_type', OptionFactType::SpotCross->value)->first();

        $this->assertNotNull($migration);
        $this->assertSame('call', $migration->attributes['side']);
        $this->assertSame('up', $migration->attributes['moved']);
        $this->assertEquals(22200, $migration->attributes['from']);
        $this->assertEquals(22400, $migration->attributes['to']);
        $this->assertSame(1, $migration->confirmed_at_index);   // knowable at the later capture

        $this->assertNotNull($cross);
        $this->assertSame('bullish', $cross->direction->value ?? $cross->direction);
        $this->assertSame('call', $cross->attributes['wall']);

        // Graph edges prove Rule 20: dynamics derived from the primary facts it read.
        $this->assertSame(2, OptionStructureFactEdge::query()->where('from_fact_id', $migration->fact_id)->count());
    }

    public function test_no_migration_when_walls_are_stable(): void
    {
        foreach ([0, 1] as $i) {
            $this->primary($i, OptionFactType::CallWall, 22200);
            $this->primary($i, OptionFactType::PutWall, 22000);
            $this->primary($i, OptionFactType::SpotPosition, 22100);
        }

        $this->assertSame([], app(DynamicsDetector::class)->detect($this->ctx()));
    }

    public function test_rule_20_21_dynamics_never_touches_primitivebuilder_or_raw_captures(): void
    {
        $src = file_get_contents((new \ReflectionClass(DynamicsDetector::class))->getFileName());
        preg_match_all('/^use (.+);/m', $src, $m);
        $imports = implode("\n", $m[1] ?? []);

        // Rule 20/21: Dynamics imports only the fact store — never PrimitiveBuilder or a raw capture.
        $this->assertStringNotContainsString('PrimitiveBuilder', $imports);
        $this->assertStringNotContainsString('OptionChainCapture', $imports);
        $this->assertStringContainsString('OptionStructureFact', $imports); // it does read the store
    }
}
