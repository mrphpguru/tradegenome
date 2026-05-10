<?php

namespace App\Domain\Execution\Metrics\DTOs;

final readonly class LegRealization
{
    public function __construct(
        public string $quantity,
        public string $grossPnl,
        public ?int $legId = null,
    ) {
    }
}
