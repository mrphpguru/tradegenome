<?php

namespace App\Domain\Dataset\DTOs;

use Carbon\CarbonImmutable;

/**
 * A live quote tick (Dataset Explorer context) — the canonical read shape for `quote`
 * datasets sourced from the Kotak live feed. Not persisted today; the DTO is declared
 * so the live reader (a later phase) has a stable shape to return.
 */
final readonly class Quote
{
    public function __construct(
        public CarbonImmutable $ts,
        public ?float $ltp = null,
        public ?float $bid = null,
        public ?float $ask = null,
    ) {}
}
