<?php

namespace App\Domain\Validation\Library\Catalog;

use App\Domain\Validation\Library\Capability\CapabilityResolver;
use App\Domain\Validation\Library\Cloning\ClonerRegistry;
use App\Domain\Validation\Library\DTOs\LibraryEntry;
use App\Domain\Validation\Library\DTOs\LibraryProfile;
use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Library\Enums\LibraryTier;
use App\Domain\Validation\Models\StrategyDefinition;
use Illuminate\Support\Collection;

/**
 * The only reader of the Strategy Library catalog (docs/strategy-lab/strategy-factory/12 §7 + 10 §5).
 * Reads house entries (created_by IS NULL, with a `library` profile), resolves each one's tier via
 * CapabilityResolver, and returns view-model LibraryEntry rows. Read-only; derive-on-read.
 *
 * `cloneable` = the tier permits it AND the family has a supporting cloner (P2 clone bridge).
 */
final class CatalogQuery
{
    private readonly int $minTrades;

    public function __construct(
        private readonly CapabilityResolver $resolver,
        private readonly ClonerRegistry $cloners,
    ) {
        $this->minTrades = (int) config('library.verification_min_trades', 30);
    }

    /**
     * @param  array<string,mixed>  $filters  category|family|difficulty|deployableOnly|search
     * @return Collection<int,LibraryEntry>
     */
    public function all(array $filters = []): Collection
    {
        return $this->houseEntries()
            ->map(fn (StrategyDefinition $s) => $this->toEntry($s))
            ->pipe(fn (Collection $entries) => $this->applyFilters($entries, $filters))
            ->values();
    }

    public function find(StrategyDefinition $strategy): LibraryEntry
    {
        return $this->toEntry($strategy);
    }

    /** @return Collection<int,StrategyDefinition> */
    private function houseEntries(): Collection
    {
        return StrategyDefinition::query()
            ->whereNull('created_by')
            ->whereNotNull('metadata_json')
            ->with('referenceBacktest')
            ->orderBy('name')
            ->get()
            ->filter(fn (StrategyDefinition $s) => isset($s->metadata_json['library']))
            ->values();
    }

    private function toEntry(StrategyDefinition $strategy): LibraryEntry
    {
        $profile = LibraryProfile::fromArray($strategy->metadata_json['library']);
        $tier = $this->resolver->resolve($strategy);

        // Evidence (P4): only Deployable entries surface a reference backtest; "Verified" = it
        // cleared the minimum-trade gate. Numbers never appear on Reference/Encyclopedia (ADR-004).
        $reference = $tier === LibraryTier::Deployable ? $strategy->referenceBacktest : null;
        $verified = $reference !== null && $reference->isVerified($this->minTrades);

        return new LibraryEntry(
            id: $strategy->id,
            name: $strategy->name,
            profile: $profile,
            tier: $tier,
            cloneable: $tier->isCloneable() && $this->cloners->supportsClone($profile->family),
            reference: $reference,
            verified: $verified,
        );
    }

    /**
     * @param  Collection<int,LibraryEntry>  $entries
     * @param  array<string,mixed>  $filters
     * @return Collection<int,LibraryEntry>
     */
    private function applyFilters(Collection $entries, array $filters): Collection
    {
        if (! empty($filters['category'])) {
            $entries = $entries->filter(fn (LibraryEntry $e) => $e->profile->category === $filters['category']);
        }
        if (! empty($filters['family']) && ($family = ExecutionFamily::tryFrom((string) $filters['family'])) !== null) {
            $entries = $entries->filter(fn (LibraryEntry $e) => $e->profile->family === $family);
        }
        if (! empty($filters['difficulty'])) {
            $entries = $entries->filter(fn (LibraryEntry $e) => $e->profile->difficulty === $filters['difficulty']);
        }
        if (! empty($filters['deployableOnly'])) {
            $entries = $entries->filter(fn (LibraryEntry $e) => $e->tier->isCloneable());
        }
        if (! empty($filters['search'])) {
            $needle = mb_strtolower((string) $filters['search']);
            $entries = $entries->filter(fn (LibraryEntry $e) => str_contains(mb_strtolower($e->name.' '.$e->profile->summary()), $needle));
        }

        return $entries;
    }
}
