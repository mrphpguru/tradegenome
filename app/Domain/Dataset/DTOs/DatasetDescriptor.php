<?php

namespace App\Domain\Dataset\DTOs;

use App\Domain\Dataset\Enums\Health;
use App\Domain\Dataset\Enums\Segment;
use Carbon\CarbonImmutable;

/**
 * A catalog entry describing one dataset (Dataset Explorer context) — its identity,
 * segment, coverage, freshness and health. This is what `catalog()`/`describe()`
 * return; the registry (Phase 2) materialises it from real storage.
 */
final readonly class DatasetDescriptor
{
    public function __construct(
        public DatasetId $id,
        public Segment $segment,
        public DatasetCoverage $coverage,
        public int $pointCount,
        public ?CarbonImmutable $lastRefreshedAt,
        public Health $health,
        public int $schemaVersion = 1,
    ) {}
}
