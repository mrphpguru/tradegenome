<?php

namespace App\Domain\Behavior\Services;

use App\Domain\Execution\Metrics\DTOs\ExecutionMetrics;
use App\Domain\Execution\Models\StrategyExecution;

final readonly class SignalDetectionContext
{
    /**
     * @param list<object> $legs
     */
    public function __construct(
        public StrategyExecution $execution,
        public ExecutionMetrics $metrics,
        public array $legs,
    ) {
    }
}
