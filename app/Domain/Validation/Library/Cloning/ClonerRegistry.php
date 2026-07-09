<?php

namespace App\Domain\Validation\Library\Cloning;

use App\Domain\Validation\Library\Enums\ExecutionFamily;

/**
 * Resolves the StrategyCloner for an execution family (docs/strategy-lab/strategy-factory/12 §5).
 * Mirrors CapabilityProviderRegistry. A family with no cloner returns null ⇒ no clone button.
 * Adding a family = one more cloner in the constructor array.
 */
final class ClonerRegistry
{
    /** @var array<string,StrategyCloner> */
    private array $cloners = [];

    /** @param StrategyCloner[] $cloners */
    public function __construct(array $cloners)
    {
        foreach ($cloners as $cloner) {
            $this->cloners[$cloner->family()->value] = $cloner;
        }
    }

    public function for(ExecutionFamily $family): ?StrategyCloner
    {
        return $this->cloners[$family->value] ?? null;
    }

    public function supportsClone(ExecutionFamily $family): bool
    {
        return $this->for($family)?->supportsClone() ?? false;
    }
}
