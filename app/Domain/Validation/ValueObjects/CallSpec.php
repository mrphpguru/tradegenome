<?php

namespace App\Domain\Validation\ValueObjects;

use App\Domain\Validation\Enums\Direction;
use Carbon\CarbonImmutable;

/**
 * The content of an influencer call (Mode B), as a pure domain value (Validation context) —
 * distinct from the persistence model (a later phase). `entryZone`/`target`/`stop` are
 * optional because a call may state only a direction.
 */
final readonly class CallSpec
{
    public function __construct(
        public string $instrument,
        public Direction $direction,
        public CarbonImmutable $calledAt,
        public string $timeframe,
        public ?float $entryZone = null,
        public ?float $target = null,
        public ?float $stop = null,
        public ?string $sourceUrl = null,
    ) {}

    /** A stated stop lets the call be scored in R; otherwise metrics fall back to percent. */
    public function hasStop(): bool
    {
        return $this->stop !== null;
    }
}
