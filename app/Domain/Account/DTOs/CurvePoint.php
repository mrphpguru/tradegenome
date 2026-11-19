<?php

namespace App\Domain\Account\DTOs;

/** An account at the end of one day (the trader's timezone). */
final readonly class CurvePoint
{
    public function __construct(
        public string $date,        // Y-m-d
        public string $balance,
        public string $broughtIn,   // net: brought in − taken out, to that day
    ) {}
}
