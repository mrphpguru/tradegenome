<?php

namespace App\Domain\Validation\ValueObjects;

use App\Domain\Validation\Enums\Operator;

/**
 * One entry condition in a strategy ruleset (Validation context): an indicator compared
 * to a value via an operator. Pure data — evaluation belongs to the StrategyEvaluator.
 */
final readonly class Condition
{
    public function __construct(
        public string $indicator,
        public Operator $operator,
        public float $value,
    ) {}
}
