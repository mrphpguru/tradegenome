<?php

namespace App\Domain\Validation\Strategy;

/**
 * A persistence condition (Validation context, Mode A): the inner condition must hold for
 * `bars` consecutive bars ending at the evaluated bar — e.g. "two consecutive closes below
 * ema5". Lets the exit DSL express multi-bar triggers a single-bar Comparison can't.
 */
final readonly class ConsecutiveCondition
{
    public function __construct(
        public Comparison|ConditionGroup $condition,
        public int $bars,
    ) {}
}
