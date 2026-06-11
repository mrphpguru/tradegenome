<?php

namespace App\Domain\MarketData\DTOs;

/**
 * Migration of an OI "wall" (the highest-OI strike on a side) from the day's open to
 * now. CE wall = resistance, PE wall = support. `shift` is current − open strike;
 * positive = the wall moved up.
 */
final readonly class WallMigration
{
    public function __construct(
        public string $side,       // CE | PE
        public ?float $openStrike,
        public ?float $curStrike,
        public ?float $shift,
        public int $openOi,
        public int $curOi,
    ) {}
}
