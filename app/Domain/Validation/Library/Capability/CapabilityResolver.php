<?php

namespace App\Domain\Validation\Library\Capability;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Library\DTOs\CapabilityVerdict;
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
        // Not expressible by any current engine (or an unknown family) → learn-only.
        if (! $this->verdict($strategy)->executable) {
            return LibraryTier::Encyclopedia;
        }

        // Runnable — Deployable if the warehouse has candles, else Reference.
        return $this->hasData($strategy) ? LibraryTier::Deployable : LibraryTier::Reference;
    }

    /**
     * The pure "can an engine express/run this?" decision, dispatched to the family provider — the
     * single expressibility answer shared by the Strategy Library and the Strategy Lab (so the two
     * surfaces never drift). Family comes from the library profile when present, else is inferred
     * from the strategy's shape (process vs ruleset), which is how user-authored Lab strategies —
     * they carry no library profile — resolve correctly.
     */
    public function verdict(StrategyDefinition $strategy): CapabilityVerdict
    {
        $family = $this->family($strategy);
        $provider = $family !== null ? $this->providers->for($family) : null;

        return $provider?->evaluate($strategy)
            ?? CapabilityVerdict::no('No engine can run this strategy yet.');
    }

    private function family(StrategyDefinition $strategy): ?ExecutionFamily
    {
        $id = $strategy->metadata_json['library']['family'] ?? null;
        if (is_string($id) && ($declared = ExecutionFamily::tryFrom($id)) !== null) {
            return $declared;
        }

        // No (or unknown) declared family — a hand-authored Lab strategy: infer from its shape.
        return match (true) {
            ! empty($strategy->process_json) => ExecutionFamily::SequentialProcess,
            ! empty($strategy->ruleset) => ExecutionFamily::SystematicSingle,
            default => null,
        };
    }

    private function hasData(StrategyDefinition $strategy): bool
    {
        $instrument = strtoupper((string) ($strategy->instrument_scope[0] ?? ''));
        $granularity = Granularity::tryFrom((string) $strategy->timeframe) ?? Granularity::M1;

        return $this->coverage->probe($instrument, $granularity) !== null;
    }
}
