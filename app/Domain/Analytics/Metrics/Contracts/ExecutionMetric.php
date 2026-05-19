<?php

namespace App\Domain\Analytics\Metrics\Contracts;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use Illuminate\Support\Collection;

/**
 * A single-value metric computed from a collection of closed
 * StrategyExecution rows.
 *
 * Implementations MUST be pure — no DB, no Carbon::now(), no static
 * mutable state. Same input → same MetricValue, every time.
 */
interface ExecutionMetric
{
    public function key(): MetricKey;

    /**
     * @param  Collection<int, \App\Domain\Execution\Models\StrategyExecution>  $closedExecutions
     */
    public function calculate(Collection $closedExecutions): MetricValue;
}
