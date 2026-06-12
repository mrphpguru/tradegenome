<?php

namespace App\Domain\Dataset\Enums;

/**
 * Catalog health of a dataset (Dataset Explorer context): freshness + completeness
 * rolled into one signal. Computed by the coverage scanner (Phase 2); declared here
 * so descriptors are fully typed from Phase 1.
 */
enum Health: string
{
    case Fresh   = 'fresh';   // up to date and complete enough
    case Stale   = 'stale';   // exists but last point is old (market-aware)
    case Partial = 'partial'; // gaps within the covered range
    case Empty   = 'empty';   // registered but no data yet

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
