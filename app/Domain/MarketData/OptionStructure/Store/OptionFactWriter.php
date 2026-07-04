<?php

namespace App\Domain\MarketData\OptionStructure\Store;

use App\Domain\MarketData\OptionStructure\Facts\OptionFact;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;

/**
 * Appends option facts idempotently and immutably (docs/option-structure-engine/03). Same contract as
 * the price-structure FactWriter: content-hash `fact_id` + insert-or-ignore ⇒ re-running a capture is a
 * no-op. Never updates or deletes. A parallel writer so Price Structure code is untouched (Rule 18).
 */
final class OptionFactWriter
{
    /**
     * @param  OptionFact[]  $facts
     * @return int number of NEW facts written
     */
    public function write(array $facts): int
    {
        if ($facts === []) {
            return 0;
        }

        $before = OptionStructureFact::query()->count();
        $now = now();
        $rows = array_map(fn (OptionFact $f) => $f->toRow() + ['created_at' => $now, 'updated_at' => $now], $facts);
        OptionStructureFact::query()->insertOrIgnore($rows);

        return OptionStructureFact::query()->count() - $before;
    }
}
