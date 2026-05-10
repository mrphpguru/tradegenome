<?php

namespace App\Domain\Execution\Metrics\DTOs;

final readonly class ExecutionMetrics
{
    public function __construct(
        public string $grossPnl,
        public string $netPnl,
        public string $totalFees,
        public string $totalQuantity,
        public string $openQuantity,
        public string $closedQuantity,
        public int $winningLegsCount,
        public int $losingLegsCount,
        public ?int $executionDurationMinutes,
        public array $legRealizations = [],
    ) {
    }
}
