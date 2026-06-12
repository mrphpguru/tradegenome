<?php

namespace App\Domain\Dataset\DTOs;

use Carbon\CarbonImmutable;

/**
 * A full option-chain snapshot at one capture instant (Dataset Explorer context) —
 * the canonical read shape for `option_chain` datasets, sourced from MD-2 captures.
 *
 * @property StrikeRow[] $strikes
 */
final readonly class ChainSnapshot
{
    /** @param StrikeRow[] $strikes */
    public function __construct(
        public CarbonImmutable $ts,
        public ?string $expiry,
        public ?float $atm,
        public array $strikes,
        public ?float $futureRef = null,
    ) {}
}
