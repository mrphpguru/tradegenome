<?php

namespace App\Domain\Dataset\DTOs;

use App\Domain\Dataset\Enums\DatasetKind;

/**
 * One instant of a replay: every dataset point that shares a timestamp, keyed by kind
 * (Dataset Explorer context, Phase 4). Produced by ReplayFrameStream's dumb merge — it
 * carries data only, no analytics or interpretation.
 */
final readonly class ReplayFrame
{
    /** @param array<string, Bar|ChainSnapshot|OiFrame|Quote> $byKind keyed by DatasetKind value */
    public function __construct(
        public \Carbon\CarbonImmutable $ts,
        public array $byKind,
    ) {}

    public function get(DatasetKind $kind): Bar|ChainSnapshot|OiFrame|Quote|null
    {
        return $this->byKind[$kind->value] ?? null;
    }
}
