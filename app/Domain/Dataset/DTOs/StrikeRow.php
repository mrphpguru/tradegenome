<?php

namespace App\Domain\Dataset\DTOs;

/**
 * One strike's open interest within a ChainSnapshot (Dataset Explorer context).
 * Models only what the MD-2 warehouse stores per strike; IV/volume are absent there
 * and therefore not represented.
 */
final readonly class StrikeRow
{
    public function __construct(
        public float $strike,
        public ?float $ceOi = null,
        public ?float $peOi = null,
    ) {}
}
