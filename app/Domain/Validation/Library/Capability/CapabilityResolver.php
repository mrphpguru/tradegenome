<?php

namespace App\Domain\Validation\Library\Capability;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Library\Enums\LibraryTier;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\StrategyCoverageProbe;

/**
 * The single source of "is this runnable, and to what degree?" for both the Strategy Library and
 * the Strategy Lab (docs/strategy-lab/strategy-factory/02 §4, ADR-003). Tier is COMPUTED every
 * read, never stored — so an entry promotes automatically as engines/data grow.
 */
class CapabilityResolver
{
    public function __construct(
        private readonly CapabilityProviderRegistry $providers,
        private readonly StrategyCoverageProbe $coverage,
    ) {}

    public function resolve(StrategyDefinition $strategy): LibraryTier
    {
        $family = $this->family($strategy);
        $provider = $family !== null ? $this->providers->for($family) : null;

        // No engine for this family (or an unknown family) → learn-only.
        if ($provider === null) {
            return LibraryTier::Encyclopedia;
        }

        // Engine exists, but this particular strategy can't be expressed by it → learn-only.
        if (! $provider->evaluate($strategy)->executable) {
            return LibraryTier::Encyclopedia;
        }

        // Runnable — Deployable if the warehouse has candles, else Reference.
        return $this->hasData($strategy) ? LibraryTier::Deployable : LibraryTier::Reference;
    }

    private function family(StrategyDefinition $strategy): ?ExecutionFamily
    {
        $id = $strategy->metadata_json['library']['family'] ?? null;

        return is_string($id) ? ExecutionFamily::tryFrom($id) : null;
    }

    private function hasData(StrategyDefinition $strategy): bool
    {
        $instrument = strtoupper((string) ($strategy->instrument_scope[0] ?? ''));
        $granularity = Granularity::tryFrom((string) $strategy->timeframe) ?? Granularity::M1;

        return $this->coverage->probe($instrument, $granularity) !== null;
    }
}
