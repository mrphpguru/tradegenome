<?php

namespace App\Domain\Account\DTOs;

/** One setup's closed trades in an account's wallet, whole period. R is the trade's result in units of its planned risk. */
final readonly class JourneySetup
{
    public function __construct(
        public string $label,
        public int $trades,
        public int $wins,
        public int $losses,
        public ?string $winRatePct,
        public ?string $averageR,
        public bool $enoughData,
    ) {}
}
