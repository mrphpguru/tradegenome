<?php

namespace App\Domain\MarketData\Structure\Strategy\Schema;

/**
 * The Price-Structure (structure_smc) condition palette — the fact-query conditions a user can compose
 * in the Builder, each backed by StructureConditionEvaluator (docs/smc-engine-clasic/20, 32).
 */
final class StructureSmcConditionSchema implements FamilyConditionSchema
{
    public function family(): string
    {
        return 'structure_smc';
    }

    public function conditions(): array
    {
        return [
            ['type' => 'bos', 'label' => 'Break of Structure (BOS)', 'direction' => true, 'lookback' => true],
            ['type' => 'choch', 'label' => 'Change of Character (CHoCH)', 'direction' => true, 'lookback' => true],
            ['type' => 'trend', 'label' => 'Trend', 'direction' => true, 'lookback' => false],
            ['type' => 'fvg_live', 'label' => 'Fair Value Gap open', 'direction' => true, 'lookback' => true],
            ['type' => 'ob_live', 'label' => 'Unmitigated Order Block', 'direction' => true, 'lookback' => false],
            ['type' => 'price_in_ob', 'label' => 'Price in Order Block (retest)', 'direction' => true, 'lookback' => false],
        ];
    }
}
