<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The full advanced option-chain grid for one underlying + expiry at one captured
 * moment. Everything derives-on-read from option_chain_captures / _strikes; nothing
 * here is stored. `capturedAt` is the snapshot instant (live = latest capture, or the
 * nearest capture ≤ a requested historical timestamp); `referenceAt` is the day-open
 * capture the % changes are measured against (null when only one capture exists yet).
 */
final readonly class ChainGridView
{
    /** @param Collection<int, ChainGridRow> $rows */
    public function __construct(
        public string $underlying,
        public string $exchange,
        public string $expiry,
        public CarbonImmutable $capturedAt,
        public ?CarbonImmutable $referenceAt,
        public ?float $spot,
        public ?float $atmStrike,
        public ?float $atmIv,
        public ?float $pcr,
        public ?float $maxPain,
        public int $daysToExpiry,
        public int $totalCeOi,
        public int $totalPeOi,
        public Collection $rows,
    ) {}
}
