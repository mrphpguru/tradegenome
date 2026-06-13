<?php

namespace App\Domain\Validation\Strategy;

use App\Domain\Validation\Enums\Operator;

/**
 * A leaf condition comparing a series to another series or a literal (Validation context,
 * Mode A) — e.g. `close > ema5` (rightRef) or `rsi > 70` (rightValue). Exactly one of
 * rightRef / rightValue is set.
 */
final readonly class Comparison
{
    public function __construct(
        public string $left,
        public Operator $operator,
        public ?string $rightRef,
        public ?float $rightValue,
    ) {}
}
