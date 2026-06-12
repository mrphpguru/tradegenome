<?php

namespace App\Domain\Dataset\DTOs;

use Carbon\CarbonImmutable;

/**
 * A derived OI-analytics frame at one instant (Dataset Explorer context) — the
 * canonical read shape for `oi_derived` datasets (PCR, max-pain, wall structure,
 * classification), sourced from the MD-3 migration/baseline layer. Every field is
 * nullable: derivation may be incomplete for a given frame.
 */
final readonly class OiFrame
{
    public function __construct(
        public CarbonImmutable $ts,
        public ?float $pcr = null,
        public ?float $maxPain = null,
        public ?string $classification = null,
        public ?float $atmShift = null,
        public ?float $callWall = null,
        public ?float $putWall = null,
    ) {}
}
