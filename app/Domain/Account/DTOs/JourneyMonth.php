<?php

namespace App\Domain\Account\DTOs;

/** The journal's closed trades in one month for an account's wallet. */
final readonly class JourneyMonth
{
    public function __construct(
        public string $month,   // Y-m
        public int $trades,
        public int $wins,
        public int $losses,
    ) {}
}
