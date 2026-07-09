<?php

namespace App\Domain\MarketData\Structure\Store;

use App\Domain\MarketData\Structure\DTOs\Fact;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Models\StructureFactEdge;

/**
 * Appends facts (and their graph edges) to the store, idempotently and immutably
 * (docs/smc-engine-clasic/06 §1, 04). Because `fact_id` is a deterministic content hash,
 * insert-or-ignore makes re-running a detector over the same bars at the same versions a no-op — so
 * backfills and retries are safe. Never updates or deletes a fact.
 */
final class FactWriter
{
    /**
     * @param  Fact[]  $facts
     * @return int the number of NEW facts written
     */
    public function write(array $facts): int
    {
        if ($facts === []) {
            return 0;
        }

        $before = StructureFact::query()->count();
        $now = now();

        $rows = array_map(fn (Fact $f) => $f->toRow() + ['created_at' => $now, 'updated_at' => $now], $facts);
        StructureFact::query()->insertOrIgnore($rows);

        $edges = [];
        foreach ($facts as $f) {
            foreach ($f->derivedFrom as $toId) {
                $edges[] = ['from_fact_id' => $f->factId, 'to_fact_id' => $toId, 'role' => 'derived_from', 'created_at' => $now, 'updated_at' => $now];
            }
        }
        if ($edges !== []) {
            StructureFactEdge::query()->insertOrIgnore($edges);
        }

        return StructureFact::query()->count() - $before;
    }
}
