<?php

namespace App\Domain\Validation\Library\Capability;

use App\Domain\Validation\Library\DTOs\CapabilityVerdict;
use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Strategy\StrategyExpressibility;

/**
 * Capability provider for single-bar systematic strategies — a thin wrapper over the existing
 * StrategyExpressibility check (docs/strategy-lab/strategy-factory/12 §4). No new logic.
 */
final class SystematicSingleCapabilityProvider implements CapabilityProvider
{
    public function __construct(private readonly StrategyExpressibility $expressibility) {}

    public function family(): ExecutionFamily
    {
        return ExecutionFamily::SystematicSingle;
    }

    public function evaluate(StrategyDefinition $strategy): CapabilityVerdict
    {
        $result = $this->expressibility->check($strategy->ruleset ?? []);

        return $result->ok
            ? CapabilityVerdict::ok()
            : CapabilityVerdict::no($result->reason ?? 'Rules are not supported by the engine.');
    }
}
