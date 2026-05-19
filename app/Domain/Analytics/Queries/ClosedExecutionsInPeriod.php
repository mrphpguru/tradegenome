<?php

namespace App\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use Illuminate\Database\Eloquent\Collection;

/**
 * Closed executions for a user, anchored on `closed_at`.
 *
 * Returns a typed Eloquent Collection — never an array or raw Builder.
 * Eager-loads the canonical relations every analytics report needs:
 *   - `legs`                          for leg-frequency metrics
 *   - `behavioralSignals`             for signal-correlation reports
 *   - `strategyVersion`               for version-aware scoping
 *   - `executionReview.currentVersion` for cognition / mismatch reports
 *
 * One extra round-trip beats an N+1 inside a metric calculator. Reports
 * that don't use a particular relation pay only the join cost, which is
 * negligible for the dataset sizes the analytics layer targets.
 *
 * This query NEVER computes metrics. It just retrieves and normalizes.
 * All analytical intelligence lives in Metrics/, CohortAnalyzer/, Reports/.
 */
final class ClosedExecutionsInPeriod
{
    /**
     * @return Collection<int, StrategyExecution>
     */
    public function run(Period $period, Scope $scope): Collection
    {
        return StrategyExecution::query()
            ->with(['legs', 'behavioralSignals', 'strategyVersion', 'executionReview.currentVersion'])
            ->where('user_id', $scope->userId)
            ->where('status', ExecutionStatus::Closed->value)
            ->where('closed_at', '>=', $period->start->utc())
            ->where('closed_at', '<',  $period->end->utc())
            ->when($scope->strategyVersionId, fn ($q, $v) => $q->where('strategy_version_id', $v))
            ->when($scope->strategyId, fn ($q, $s) => $q->whereHas(
                'strategyVersion',
                fn ($sub) => $sub->where('strategy_id', $s),
            ))
            ->when($scope->symbol, fn ($q, $sym) => $q->where('symbol', $sym))
            ->when($scope->market, fn ($q, $m) => $q->where('market', $m->value))
            ->when($scope->environment, fn ($q, $e) => $q->where('execution_environment', $e->value))
            ->orderBy('closed_at')
            ->orderBy('id')
            ->get();
    }
}
