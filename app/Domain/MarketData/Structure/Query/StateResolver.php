<?php

namespace App\Domain\MarketData\Structure\Query;

use App\Domain\MarketData\Structure\Models\StructureFact;

/**
 * Resolves the lifecycle state of a structure fact as of a bar (docs/smc-engine-clasic/05 §2). State
 * is a projection over lifecycle facts, never a stored flag: a fact is `invalidated` if an
 * invalidation fact targets it, else `mitigated` if a mitigation/fill fact targets it, else `live` —
 * all filtered to `confirmed_at <= asOf`, so the same fact is `live` at one bar and `mitigated` later
 * with nothing mutated.
 */
final class StateResolver
{
    /** @var string[] */
    private const INVALIDATION = ['structure.invalidation', 'orderflow.invalidation'];

    /** @var string[] */
    private const MITIGATION = ['imbalance.fill', 'orderflow.mitigation'];

    /** @return 'live'|'mitigated'|'invalidated' */
    public function state(StructureFact $fact, int $asOfIndex): string
    {
        if ($this->hasLifecycle($fact->fact_id, self::INVALIDATION, $asOfIndex)) {
            return 'invalidated';
        }
        if ($this->hasLifecycle($fact->fact_id, self::MITIGATION, $asOfIndex)) {
            return 'mitigated';
        }

        return 'live';
    }

    /** @param string[] $types */
    private function hasLifecycle(string $factId, array $types, int $asOfIndex): bool
    {
        return StructureFact::query()
            ->where('lifecycle_of', $factId)
            ->whereIn('fact_type', $types)
            ->where('confirmed_at_index', '<=', $asOfIndex)
            ->exists();
    }
}
