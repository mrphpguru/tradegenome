<?php

namespace App\Domain\MarketData\Structure\Query;

use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Models\StructureFact;
use Illuminate\Support\Collection;

/**
 * The sole read API for structure facts (docs/smc-engine-clasic/07). Every query is temporal —
 * evaluated *as of* a bar index — and the engine returns only facts with `confirmed_at_index <= asOf`.
 * No consumer can look ahead, because this is the only door and it enforces the filter centrally.
 *
 * MVP surface: as-of-T fetch (optionally typed) + latest-before. Windowed / geometric / graph
 * predicates land with the layers that need them (doc 19).
 */
final class StructureQueryEngine
{
    /**
     * Facts on a scope knowable as of $asOfIndex, oldest→newest (deterministic order).
     *
     * @return Collection<int, StructureFact>
     */
    public function asOf(string $symbol, string $timeframe, int $asOfIndex, ?FactType $type = null): Collection
    {
        return $this->base($symbol, $timeframe, $asOfIndex)
            ->when($type !== null, fn ($q) => $q->where('fact_type', $type->value))
            ->orderBy('confirmed_at_index')
            ->orderBy('fact_id')
            ->get();
    }

    /** The most recently confirmed fact of a type as of $asOfIndex, or null. */
    public function latest(string $symbol, string $timeframe, int $asOfIndex, FactType $type): ?StructureFact
    {
        return $this->base($symbol, $timeframe, $asOfIndex)
            ->where('fact_type', $type->value)
            ->orderByDesc('confirmed_at_index')
            ->orderByDesc('fact_id')
            ->first();
    }

    public function exists(string $symbol, string $timeframe, int $asOfIndex, FactType $type): bool
    {
        return $this->base($symbol, $timeframe, $asOfIndex)
            ->where('fact_type', $type->value)
            ->exists();
    }

    /** The as-of-T scoped base query — the one place the no-look-ahead filter is applied. */
    private function base(string $symbol, string $timeframe, int $asOfIndex)
    {
        return StructureFact::query()
            ->where('symbol', strtoupper($symbol))
            ->where('timeframe', $timeframe)
            ->where('confirmed_at_index', '<=', $asOfIndex);
    }
}
