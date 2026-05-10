<?php

namespace App\Domain\Trades\DTOs;

use Carbon\CarbonImmutable;

final class ClosePositionData
{
    public function __construct(
        public readonly string $exitPrice,
        public readonly CarbonImmutable $closedAt,
    ) {
    }
}
