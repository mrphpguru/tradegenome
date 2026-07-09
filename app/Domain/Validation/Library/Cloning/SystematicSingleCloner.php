<?php

namespace App\Domain\Validation\Library\Cloning;

use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Models\StrategyDefinition;

/**
 * Clones a single-bar systematic strategy — deep-copies the flat `ruleset` (03 §5).
 */
final class SystematicSingleCloner extends AbstractStrategyCloner
{
    public function family(): ExecutionFamily
    {
        return ExecutionFamily::SystematicSingle;
    }

    protected function bindingAttributes(StrategyDefinition $house): array
    {
        return [
            'ruleset' => $house->ruleset ?? [],
            'position_plan' => $house->position_plan,
        ];
    }
}
