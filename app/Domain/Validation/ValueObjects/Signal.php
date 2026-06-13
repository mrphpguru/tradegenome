<?php

namespace App\Domain\Validation\ValueObjects;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\SignalKind;
use Carbon\CarbonImmutable;

/**
 * A point-in-time entry/exit signal produced by evaluating a Ruleset over a bar stream
 * (Validation context, Mode A). Pure data — the StrategyEvaluator emits these; the run
 * engine turns them into trades.
 */
final readonly class Signal
{
    public function __construct(
        public CarbonImmutable $ts,
        public SignalKind $kind,
        public Direction $direction,
    ) {}
}
