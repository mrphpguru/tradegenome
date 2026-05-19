<?php

namespace App\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Review\Models\ExecutionReviewVersion;
use Illuminate\Database\Eloquent\Collection;

/**
 * Execution review versions anchored on `submitted_at`.
 *
 * Each row is one immutable snapshot of trader cognition (a single
 * submit or revision). Revisions appear as separate rows — the analytics
 * layer surfaces all of them; consumers decide whether they want only
 * the latest per review.
 *
 * Returns typed Eloquent Collection. No computation.
 */
final class ReviewVersionsInPeriod
{
    /**
     * @return Collection<int, ExecutionReviewVersion>
     */
    public function run(Period $period, Scope $scope): Collection
    {
        return ExecutionReviewVersion::query()
            ->with('review.execution')
            ->whereHas('review', function ($q) use ($scope) {
                $q->where('user_id', $scope->userId)
                    ->when($scope->strategyVersionId, fn ($s, $v) => $s->where('strategy_version_id', $v));

                if ($scope->strategyId || $scope->symbol || $scope->market || $scope->environment) {
                    $q->whereHas('execution', function ($e) use ($scope) {
                        $e->when($scope->strategyId, fn ($s, $sid) => $s->whereHas(
                            'strategyVersion',
                            fn ($sv) => $sv->where('strategy_id', $sid),
                        ))
                            ->when($scope->symbol, fn ($s, $sym) => $s->where('symbol', $sym))
                            ->when($scope->market, fn ($s, $m) => $s->where('market', $m->value))
                            ->when($scope->environment, fn ($s, $env) => $s->where('execution_environment', $env->value));
                    });
                }
            })
            ->where('submitted_at', '>=', $period->start->utc())
            ->where('submitted_at', '<',  $period->end->utc())
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->get();
    }
}
