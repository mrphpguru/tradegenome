<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\DTOs\ArchetypeDefinition;
use App\Domain\MarketData\DTOs\PrimitiveSet;
use App\Domain\MarketData\Services\ArchetypeRegistry;
use ReflectionClass;
use ReflectionProperty;
use Tests\TestCase;

/**
 * The CI config-lint for the archetype registry (MK-1_ARCHETYPE_ENGINE.md §9). A malformed
 * cascade must fail the build here, never silently misbehave at runtime.
 */
class ArchetypeRegistryLintTest extends TestCase
{
    /** @return list<ArchetypeDefinition> */
    private function definitions(): array
    {
        return (new ArchetypeRegistry)->definitions();
    }

    public function test_exactly_one_terminal_archetype(): void
    {
        $terminals = array_filter($this->definitions(), fn (ArchetypeDefinition $d) => $d->terminal);

        $this->assertCount(1, $terminals);
    }

    public function test_the_terminal_is_last_in_the_cascade(): void
    {
        $defs = $this->definitions();
        $last = end($defs);

        $this->assertTrue($last->terminal, 'The highest-order definition must be the terminal fallback.');
    }

    public function test_ids_are_unique_and_match_the_append_only_set(): void
    {
        $ids = array_map(fn (ArchetypeDefinition $d) => $d->id, $this->definitions());

        $this->assertSame($ids, array_unique($ids), 'Duplicate archetype ids.');
        $this->assertEqualsCanonicalizing(ArchetypeRegistry::REGISTERED_IDS, $ids, 'Live ids drifted from the append-only set.');
        $this->assertCount(8, $ids);
    }

    public function test_orders_are_unique_and_strictly_increasing(): void
    {
        $orders = array_map(fn (ArchetypeDefinition $d) => $d->order, $this->definitions());

        $this->assertSame($orders, array_unique($orders), 'Duplicate cascade orders.');
        $sorted = $orders;
        sort($sorted);
        $this->assertSame($sorted, $orders, 'Definitions must be returned in strictly increasing order.');
    }

    public function test_every_referenced_threshold_exists_in_config(): void
    {
        $available = array_keys(config('marketdata.primitives.thresholds'));

        foreach ($this->definitions() as $def) {
            foreach ($def->thresholdKeys as $key) {
                $this->assertContains($key, $available, "Archetype '{$def->id}' references missing threshold '{$key}'.");
            }
        }
    }

    public function test_every_referenced_primitive_exists_on_the_primitive_set(): void
    {
        $properties = array_map(
            fn (ReflectionProperty $p) => $p->getName(),
            (new ReflectionClass(PrimitiveSet::class))->getProperties(ReflectionProperty::IS_PUBLIC),
        );

        foreach ($this->definitions() as $def) {
            foreach ($def->primitiveKeys as $key) {
                $this->assertContains($key, $properties, "Archetype '{$def->id}' references missing primitive '{$key}'.");
            }
        }
    }

    public function test_activation_and_surface_targets_are_valid(): void
    {
        foreach ($this->definitions() as $def) {
            $this->assertContains($def->activation, ['active', 'shadow'], "Archetype '{$def->id}' has an invalid activation.");
            if ($def->surfaceAs !== null) {
                $this->assertContains($def->surfaceAs, ArchetypeRegistry::MVA_SURFACE_IDS, "Archetype '{$def->id}' surfaces as a non-MVA id.");
            }
        }
    }

    public function test_the_mva_set_is_the_four_phase_one_outcomes(): void
    {
        $this->assertCount(4, ArchetypeRegistry::MVA_SURFACE_IDS);
        $this->assertEqualsCanonicalizing(
            ['diffuse', 'at_support', 'at_resistance', 'compression'],
            ArchetypeRegistry::MVA_SURFACE_IDS,
        );
    }
}
