<?php

namespace App\Domain\MarketData\Acquisition\DTOs;

/**
 * Row accounting for a sync chunk/run: how many bars the provider returned (fetched), how many
 * were new (inserted) vs already present and re-upserted (updated = "duplicates" in audit terms).
 */
final class SyncCounts
{
    public function __construct(
        public int $fetched = 0,
        public int $inserted = 0,
        public int $updated = 0,
    ) {}

    public static function zero(): self
    {
        return new self;
    }

    public function plus(self $other): self
    {
        return new self(
            $this->fetched + $other->fetched,
            $this->inserted + $other->inserted,
            $this->updated + $other->updated,
        );
    }
}
