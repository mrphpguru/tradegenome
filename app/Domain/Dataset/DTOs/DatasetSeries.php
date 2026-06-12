<?php

namespace App\Domain\Dataset\DTOs;

/**
 * The typed result of a gateway read (Dataset Explorer context): the dataset identity,
 * its time-ordered points (one of Bar[] | ChainSnapshot[] | OiFrame[] | Quote[],
 * homogeneous per kind), and any gaps detected within the requested window — gaps are
 * surfaced, never silently dropped.
 */
final readonly class DatasetSeries
{
    /**
     * @param  array<int, Bar|ChainSnapshot|OiFrame|Quote>  $points
     * @param  TimeWindow[]  $gaps
     */
    public function __construct(
        public DatasetId $id,
        public array $points,
        public array $gaps = [],
    ) {}

    public function count(): int
    {
        return count($this->points);
    }

    public function isEmpty(): bool
    {
        return $this->points === [];
    }
}
