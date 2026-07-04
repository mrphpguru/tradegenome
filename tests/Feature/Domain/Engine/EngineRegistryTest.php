<?php

namespace Tests\Feature\Domain\Engine;

use App\Domain\Engine\Contracts\Engine;
use App\Domain\Engine\EngineRegistry;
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
        $this->assertSame(['price'], $registry->namespaces()); // Price is the only engine so far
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
