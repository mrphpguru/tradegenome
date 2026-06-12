<?php

namespace App\Domain\Dataset\DTOs;

use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;

/**
 * The composite identity of a dataset (Dataset Explorer context):
 * (kind, instrument, source, granularity). Used as the `datasets` registry unique
 * key and as the reader-map / cache key — so `key()` and equality must be stable.
 */
final readonly class DatasetId
{
    public function __construct(
        public DatasetKind $kind,
        public string $instrument,
        public DataSource $source,
        public Granularity $granularity,
    ) {}

    public function key(): string
    {
        return implode(':', [
            $this->kind->value,
            $this->instrument,
            $this->source->value,
            $this->granularity->value,
        ]);
    }

    public function equals(self $other): bool
    {
        return $this->key() === $other->key();
    }

    public function __toString(): string
    {
        return $this->key();
    }
}
