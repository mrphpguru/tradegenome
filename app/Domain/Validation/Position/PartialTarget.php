<?php

namespace App\Domain\Validation\Position;

/**
 * A single partial-profit tranche (Validation context, P3-M1): book `quantity` units when price
 * has moved `points` in favour of the position. The only exit-ladder tranche M1 implements
 * besides the remainder runner.
 */
final readonly class PartialTarget
{
    public function __construct(
        public int $quantity,
        public float $points,
    ) {}
}
