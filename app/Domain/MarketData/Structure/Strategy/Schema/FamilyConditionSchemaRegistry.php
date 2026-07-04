<?php

namespace App\Domain\MarketData\Structure\Strategy\Schema;

/**
 * Resolves a family's editable condition schema (docs/smc-engine-clasic/20; todo — Strategy Factory
 * stays family-driven). Same registry pattern as the platform's other registries: constructed with the
 * live schemas in DomainServiceProvider; a family with no schema is not editable in the Builder yet.
 * Adding a family (structure_option / behavior / market_state) = one more schema in the constructor.
 */
final class FamilyConditionSchemaRegistry
{
    /** @var array<string,FamilyConditionSchema> */
    private array $schemas = [];

    /** @param FamilyConditionSchema[] $schemas */
    public function __construct(array $schemas)
    {
        foreach ($schemas as $schema) {
            $this->schemas[$schema->family()] = $schema;
        }
    }

    public function for(string $family): ?FamilyConditionSchema
    {
        return $this->schemas[$family] ?? null;
    }
}
