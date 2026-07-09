<?php

namespace App\Domain\Validation\Library\Cloning;

use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Models\User;

/**
 * Materializes a house library entry as a fresh, user-owned, editable StrategyDefinition
 * (docs/strategy-lab/strategy-factory/03_CLONE_BRIDGE.md + 12 §5). One cloner per execution family.
 * A family whose engine can't yet run reports supportsClone() = false (or registers no cloner) —
 * so the Detail page shows no clone button (ADR-002).
 */
interface StrategyCloner
{
    public function family(): ExecutionFamily;

    public function supportsClone(): bool;

    public function cloneInto(StrategyDefinition $house, User $user): StrategyDefinition;
}
