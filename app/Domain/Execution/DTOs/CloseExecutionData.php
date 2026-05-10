<?php

namespace App\Domain\Execution\DTOs;

use App\Domain\Execution\Enums\LegKind;
use Carbon\CarbonImmutable;

/**
 * Data for the final closing leg.
 *
 *   - side is derived by CloseExecutionAction (long → Sell to close, short → Buy to close)
 *   - kind defaults to Exit; pass Stop or Target to record the exit reason
 *   - quantity null = close remaining open quantity computed from prior legs
 */
final class CloseExecutionData
{
    public function __construct(
        public readonly string $price,
        public readonly CarbonImmutable $executedAt,
        public readonly LegKind $kind = LegKind::Exit,
        public readonly ?string $quantity = null,
        public readonly ?string $fees = null,
        public readonly ?string $brokerOrderId = null,
        public readonly ?string $notes = null,
    ) {
    }
}
