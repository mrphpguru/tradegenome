<?php

namespace App\Domain\Execution\DTOs;

final readonly class StrategyOperationalStateData
{
    public function __construct(
        public int $openCount,
        public int $plannedCount,
        public ?string $oldestOpenAt,
        public int $needsReviewCount,
    ) {}
}
