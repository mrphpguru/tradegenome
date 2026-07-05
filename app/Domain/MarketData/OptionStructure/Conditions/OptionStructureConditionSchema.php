<?php

namespace App\Domain\MarketData\OptionStructure\Conditions;

use App\Domain\MarketData\Structure\Strategy\Schema\FamilyConditionSchema;

/**
 * The Option-Structure (structure_option) condition palette — the fact-query conditions a user can
 * compose in the Builder, each backed by OptionConditionEvaluator (docs/option-structure-engine;
 * FACT_CATALOG). Registering this schema makes the option family editable in the same Builder as
 * price — the family-driven design pays off: a new engine is a schema, not new UI.
 */
final class OptionStructureConditionSchema implements FamilyConditionSchema
{
    public function family(): string
    {
        return 'structure_option';
    }

    public function conditions(): array
    {
        return [
            ['type' => 'archetype_is', 'label' => 'Archetype is', 'direction' => false, 'lookback' => false],
            ['type' => 'spot_crossed', 'label' => 'Spot crossed a wall', 'direction' => true, 'lookback' => false],
            ['type' => 'wall_migrated', 'label' => 'Wall migrated', 'direction' => false, 'lookback' => false],
            ['type' => 'pcr_above', 'label' => 'PCR above', 'direction' => false, 'lookback' => false],
            ['type' => 'pcr_below', 'label' => 'PCR below', 'direction' => false, 'lookback' => false],
            ['type' => 'spot_out_of_band', 'label' => 'Spot out of band', 'direction' => false, 'lookback' => false],
        ];
    }
}
