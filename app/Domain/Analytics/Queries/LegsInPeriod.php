<?php

namespace App\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Execution\Models\TradeLeg;
use Illuminate\Database\Eloquent\Collection;

/**
 * Trade legs anchored on `executed_at`, scoped through the owning
 * StrategyExecution. Useful for leg-level frequency analysis that
 * doesn't care about whether the execution is closed (e.g. live
 * scale-in cadence over the last week).
 *
 * Returns typed Eloquent Collection. No computation.
 */
final class LegsInPeriod
{
    /**
     * @return Collection<int, TradeLeg>
     */
    public function run(Period $period, Scope $scope): Collection
    {
        return TradeLeg::query()
            ->with('execution')
            ->whereHas('execution', function ($q) use ($scope) {
                $q->where('user_id', $scope->userId)
                    ->when($scope->strategyVersionId, fn ($s, $v) => $s->where('strategy_version_id', $v))
                    ->when($scope->strategyId, fn ($s, $sid) => $s->whereHas(
                        'strategyVersion',
                        fn ($sv) => $sv->where('strategy_id', $sid),
                    ))
                    ->when($scope->symbol, fn ($s, $sym) => $s->where('symbol', $sym))
                    ->when($scope->market, fn ($s, $m) => $s->where('market', $m->value))
                    ->when($scope->environment, fn ($s, $e) => $s->where('execution_environment', $e->value));
            })
            ->where('executed_at', '>=', $period->start->utc())
            ->where('executed_at', '<',  $period->end->utc())
            ->orderBy('executed_at')
            ->orderBy('id')
            ->get();
    }
}
