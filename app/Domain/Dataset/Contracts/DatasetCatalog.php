<?php

namespace App\Domain\Dataset\Contracts;

use App\Domain\Dataset\DTOs\DatasetCoverage;
use App\Domain\Dataset\DTOs\DatasetDescriptor;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\TimeWindow;
use Illuminate\Support\Collection;

/**
 * Discovery side of the Dataset Explorer context: what datasets exist and how complete
 * they are. Implemented by the registry (Phase 2); declared here so the gateway can
 * depend on the seam from Phase 1.
 */
interface DatasetCatalog
{
    /** @return Collection<int, DatasetDescriptor> */
    public function all(): Collection;

    public function describe(DatasetId $id): ?DatasetDescriptor;

    public function coverage(DatasetId $id, TimeWindow $window): DatasetCoverage;
}
