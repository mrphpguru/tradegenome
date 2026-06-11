<?php

namespace App\Domain\MarketData\DTOs;

/**
 * One row of the intraday migration timeline — the CE wall (resistance), PE wall
 * (support), and ATM at a capture time. Shows walls walking through the session.
 */
final readonly class MigrationTimelinePoint
{
    public function __construct(
        public string $time,     // HH:MM IST
        public ?float $ceWall,
        public ?float $peWall,
        public ?float $atm,
        public ?float $pcr,
    ) {}
}
