<?php

namespace App\Domain\MarketData\Structure\Store;

use App\Domain\MarketData\Structure\DTOs\Fact;
use App\Domain\MarketData\Structure\Models\StructureFact;

/**
 * Appends facts to the store, idempotently and immutably (docs/smc-engine-clasic/06 §1). Because
 * `fact_id` is a deterministic content hash, insert-or-ignore makes re-running a detector over the
 * same bars at the same versions a no-op — so backfills and retries are safe. Never updates or
 * deletes a fact.
 *
 * @return int the number of NEW facts written
 */
final class FactWriter
{
    /** @param Fact[] $facts */
    public function write(array $facts): int
    {
        if ($facts === []) {
            return 0;
        }

        $before = StructureFact::query()->count();

        $now = now();
        $rows = array_map(function (Fact $f) use ($now) {
            return $f->toRow() + ['created_at' => $now, 'updated_at' => $now];
        }, $facts);

        // insertOrIgnore skips rows whose unique fact_id already exists → idempotent append.
        StructureFact::query()->insertOrIgnore($rows);

        return StructureFact::query()->count() - $before;
    }
}
