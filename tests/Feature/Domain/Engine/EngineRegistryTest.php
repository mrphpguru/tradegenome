<?php

namespace Tests\Feature\Domain\Engine;

use App\Domain\Engine\Contracts\Engine;
use App\Domain\Engine\EngineRegistry;
use App\Domain\MarketData\OptionStructure\OptionStructureEngine;
use App\Domain\MarketData\Structure\PriceStructureEngine;
use Tests\TestCase;

/**
 * Engine Platform · Step 1 extraction (docs/engine-platform). Price Structure is a registered,
 * discoverable, self-describing Engine #1 — additively, with no behaviour change (Platform Stability
 * Rule 18; the rest of the suite proves nothing else moved).
 */
class EngineRegistryTest extends TestCase
{
    public function test_price_structure_is_registered_as_engine_1(): void
    {
        $registry = app(EngineRegistry::class);

        $this->assertTrue($registry->has('price'));
        $this->assertInstanceOf(PriceStructureEngine::class, $registry->get('price'));
        $this->assertInstanceOf(Engine::class, $registry->get('price'));
        $this->assertSame('price', $registry->namespaces()[0]); // Price is Engine #1
    }

    public function test_option_structure_is_registered_as_engine_2_phase_0(): void
    {
        $registry = app(EngineRegistry::class);

        // Phase 0: the second engine registers with a manifest, no detectors/facts yet.
        $this->assertTrue($registry->has('option'));
        $this->assertInstanceOf(OptionStructureEngine::class, $registry->get('option'));

        $m = $registry->get('option')->manifest();
        $this->assertSame('capture', $m->atom);
        $this->assertSame(['underlying', 'series', 'cadence'], $m->scopeKey);
        $this->assertContains('option.archetype', $m->factTypes);       // declared, emitted in Phase 1
        $this->assertContains('Option.AtSupport', $m->publishedConditions);
        // The platform now hosts two structurally different engines, additively.
        $this->assertCount(2, $registry->all());
    }

    public function test_the_manifest_describes_the_live_engine(): void
    {
        $m = app(EngineRegistry::class)->get('price')->manifest();

        $this->assertSame('price', $m->namespace);
        $this->assertSame('bar', $m->atom);
        $this->assertSame(['symbol', 'timeframe'], $m->scopeKey);

        // Fact types are derived from the live FactType enum — includes the shipped layers.
        $this->assertContains('swing.high', $m->factTypes);
        $this->assertContains('structure.bos', $m->factTypes);
        $this->assertContains('orderflow.order_block', $m->factTypes);

        // Published conditions are derived from the live condition schema.
        $this->assertContains('Price.bos', $m->publishedConditions);
        $this->assertContains('Price.price_in_ob', $m->publishedConditions);

        $this->assertContains('detector', $m->versionAxes);
    }
}
