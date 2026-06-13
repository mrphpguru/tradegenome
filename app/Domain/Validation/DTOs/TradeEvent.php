<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use Carbon\CarbonImmutable;

/**
 * One completed trade produced by the StrategyEvaluator (Validation context, Mode A): an
 * entry edge matched to the exit rule that closed it. Deliberately carries NO PnL — this
 * phase converts rules into trade events only; return/metrics are a later phase.
 */
final readonly class TradeEvent
{
    public function __construct(
        public Direction $direction,
        public CarbonImmutable $entryAt,
        public float $entryPrice,
        public CarbonImmutable $exitAt,
        public float $exitPrice,
        public int $barsHeld,
        public ExitKind $exitReason,
    ) {}
}
