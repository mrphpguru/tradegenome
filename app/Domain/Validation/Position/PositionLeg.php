<?php

namespace App\Domain\Validation\Position;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use Carbon\CarbonImmutable;

/**
 * One lot-leg of a completed trade after position accounting (Validation context, P3-M1): a slice
 * of the entry quantity that exited at its own price/time/reason. A single-exit trade is one leg;
 * a "book 2, run 1" trade is two legs sharing an entry. `pnlPoints` is per-leg (quantity × move).
 */
final readonly class PositionLeg
{
    public function __construct(
        public int $quantity,
        public Direction $direction,
        public CarbonImmutable $entryAt,
        public float $entryPrice,
        public CarbonImmutable $exitAt,
        public float $exitPrice,
        public ExitKind $exitReason,
    ) {}

    /** Per-leg PnL in price points: quantity × directional move. */
    public function pnlPoints(): float
    {
        return $this->quantity * ($this->exitPrice - $this->entryPrice) * $this->direction->sign();
    }
}
