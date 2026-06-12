<?php

namespace App\Domain\Dataset\Contracts;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;

/**
 * Ingest side of the Dataset Explorer context — fetches/refreshes a source into
 * storage. This is the generalisation of the MarketDataProviderInterface seam from
 * docs/marketdataarchitecture.md. Declared in Phase 1; implementations (SmartAPI
 * historical, etc.) arrive with their stores (Phase 5).
 */
interface DatasetProvider
{
    public function source(): DataSource;

    /** @return iterable<int, mixed> raw ingest points for the window (provider-shaped) */
    public function fetch(string $instrument, TimeWindow $window): iterable;
}
