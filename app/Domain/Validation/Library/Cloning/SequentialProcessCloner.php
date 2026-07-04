<?php

namespace App\Domain\Validation\Library\Cloning;

use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Models\StrategyDefinition;

/**
 * Clones a sequential/discretionary strategy — deep-copies the `process_json` StrategyProcess (03 §5).
 */
final class SequentialProcessCloner extends AbstractStrategyCloner
{
    public function family(): ExecutionFamily
    {
        return ExecutionFamily::SequentialProcess;
    }

    protected function bindingAttributes(StrategyDefinition $house): array
    {
        return [
            'process_json' => $house->process_json ?? [],
            'position_plan' => $house->position_plan,
        ];
    }
}
