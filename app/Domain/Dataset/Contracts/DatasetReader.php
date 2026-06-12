<?php

namespace App\Domain\Dataset\Contracts;

use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\DatasetSeries;
use App\Domain\Dataset\Enums\DatasetKind;

/**
 * Reads one kind of market data from its real storage into canonical DTOs (Dataset
 * Explorer context). One implementation per DatasetKind (Phase 3); the gateway builds
 * its routing map from each reader's `kind()`. Readers are read-only and never write.
 */
interface DatasetReader
{
    public function kind(): DatasetKind;

    public function read(DatasetQuery $query): DatasetSeries;
}
