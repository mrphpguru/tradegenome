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
        public ?int $bidQty = null,
        public ?int $askQty = null,
        public ?float $openInterest = null,
        public ?float $volume = null,
    ) {}

    /** Mid price, or null when either side of the book is unobserved. */
    public function mid(): ?float
    {
        return $this->bid === null || $this->ask === null ? null : ($this->bid + $this->ask) / 2;
    }
}
