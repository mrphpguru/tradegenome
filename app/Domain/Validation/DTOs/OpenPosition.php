<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\Direction;
use Carbon\CarbonImmutable;

/**
 * A position still open at the end of an evaluation window (Validation context) — entered but
 * not yet closed. Surfaced for the forward test's live "open position" card. No PnL.
 */
final readonly class OpenPosition
{
    public function __construct(
        public Direction $direction,
        public CarbonImmutable $entryAt,
        public float $entryPrice,
        public int $barsHeld,
    ) {}
}
