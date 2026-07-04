<?php

namespace App\Domain\Validation\Library\Capability;

use App\Domain\Validation\Library\Enums\ExecutionFamily;

/**
 * Resolves the CapabilityProvider for an execution family (docs/strategy-lab/strategy-factory/
 * 02 §3.1). Same shape as CandleAcquisitionRegistry — constructed with the live providers in
 * DomainServiceProvider. A family with no registered provider returns null ⇒ Encyclopedia.
 * Adding a family = one more provider in the constructor array.
 */
final class CapabilityProviderRegistry
{
    /** @var array<string,CapabilityProvider> */
    private array $providers = [];

    /** @param CapabilityProvider[] $providers */
    public function __construct(array $providers)
    {
        foreach ($providers as $provider) {
            $this->providers[$provider->family()->value] = $provider;
        }
    }

    public function for(ExecutionFamily $family): ?CapabilityProvider
    {
        return $this->providers[$family->value] ?? null;
    }
}
