<?php

namespace App\Domain\Validation\Library\Capability;

use App\Domain\Validation\Library\DTOs\CapabilityVerdict;
use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Models\StrategyDefinition;

/**
 * Answers "can the current engine express/run this strategy?" for ONE execution family — the
 * generalization of StrategyExpressibility (docs/strategy-lab/strategy-factory/02 §3). Pure: no
 * candles, no run. Registering a provider for a family is the single act that promotes every
 * catalog entry of that family from Encyclopedia toward Deployable.
 */
interface CapabilityProvider
{
    public function family(): ExecutionFamily;

    public function evaluate(StrategyDefinition $strategy): CapabilityVerdict;
}
