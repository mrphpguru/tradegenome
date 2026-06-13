<?php

namespace App\Domain\Dataset\DTOs;

use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;

/**
 * A read request against the gateway (Dataset Explorer context): which kind of data,
 * for which instrument, over which window. `source` is optional — null lets the
 * gateway/reader apply default per-kind provenance precedence (intraday→live,
 * EOD history→bhavcopy); set it to pin a specific source.
 */
final readonly class DatasetQuery
{
    public function __construct(
        public DatasetKind $kind,
        public string $instrument,
        public TimeWindow $window,
        public ?DataSource $source = null,
        public ?string $contractExpiry = null, // candle/futures: pin one contract ('' = spot/continuous)
    ) {}

    public function granularity(): Granularity
    {
        return $this->window->granularity;
    }
}
