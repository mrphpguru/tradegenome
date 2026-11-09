<?php

namespace App\Domain\Execution\Repositories\Eloquent;

use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\StrategyOperationalStateData;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class EloquentStrategyExecutionRepository implements StrategyExecutionRepository
{
    public function create(ExecutionPlanData $data, ExecutionStatus $status): StrategyExecution
    {
        $payload = $data->toArray();
        $payload['status'] = $status->value;

        return StrategyExecution::create($payload);
    }

    public function update(StrategyExecution $execution, array $attributes): StrategyExecution
    {
        $execution->fill($attributes);
        $execution->save();

        return $execution->refresh();
    }

    public function findById(int $id): ?StrategyExecution
    {
        return StrategyExecution::find($id);
    }

    public function findForUser(int $id, int $userId): ?StrategyExecution
    {
        return StrategyExecution::query()
            ->where('id', $id)
            ->where('user_id', $userId)
            ->first();
    }

    public function listForUser(int $userId, int $perPage = 25, array $filters = []): LengthAwarePaginator
    {
        return StrategyExecution::query()
            ->with(['strategyVersion.strategy'])
            ->where('user_id', $userId)
            ->when(!empty($filters['search']), function (Builder $q) use ($filters) {
                $search = '%' . $filters['search'] . '%';
                $q->where(function ($sub) use ($search) {
                    $sub->where('symbol', 'like', $search)
                        ->orWhereHas('strategyVersion.strategy', function ($strategyQuery) use ($search) {
                            $strategyQuery->where('name', 'like', $search);
                        });
                });
            })
            ->when(!empty($filters['status']), function (Builder $q) use ($filters) {
                $q->where('status', $filters['status']);
            })
            ->when(!empty($filters['environment']), function (Builder $q) use ($filters) {
                $q->where('execution_environment', $filters['environment']);
            })
            ->when(!empty($filters['market']), function (Builder $q) use ($filters) {
                $q->where('market', $filters['market']);
            })
            ->when(!empty($filters['setup']), function (Builder $q) use ($filters) {  // 66_TRADE_SETUP_TAG.md
                $filters['setup'] === 'untagged'
                    ? $q->whereNull('sentinel_setup')->where('imported_from', 'coindcx_futures')
                    : $q->where('sentinel_setup', $filters['setup']);
            })
            ->when(!empty($filters['wallet']), function (Builder $q) use ($filters) {
                $q->where('funding_wallet', $filters['wallet']);
            })
            ->orderByDesc('planned_at')
            ->paginate($perPage);
    }

    public function recentForUser(int $userId, int $limit = 5, ?ExecutionEnvironment $env = null): Collection
    {
        return StrategyExecution::query()
            ->where('user_id', $userId)
            ->when($env, fn (Builder $q) => $q->where('execution_environment', $env->value))
            ->orderByDesc('planned_at')
            ->limit($limit)
            ->get();
    }

    public function countForUserByStatus(int $userId, ExecutionStatus $status, ?ExecutionEnvironment $env = null): int
    {
        return StrategyExecution::query()
            ->where('user_id', $userId)
            ->where('status', $status->value)
            ->when($env, fn (Builder $q) => $q->where('execution_environment', $env->value))
            ->count();
    }

    public function recentForStrategy(int $strategyId, int $limit = 10): Collection
    {
        return StrategyExecution::query()
            ->whereHas('strategyVersion', fn ($q) => $q->where('strategy_id', $strategyId))
            ->orderByDesc('planned_at')
            ->limit($limit)
            ->get();
    }

    public function aggregatesForStrategy(int $strategyId, ?ExecutionEnvironment $env = null): array
    {
        $row = StrategyExecution::query()
            ->join('strategy_versions', 'strategy_executions.strategy_version_id', '=', 'strategy_versions.id')
            ->where('strategy_versions.strategy_id', $strategyId)
            ->when($env, fn (Builder $q) => $q->where('strategy_executions.execution_environment', $env->value))
            ->selectRaw('
                COUNT(*) AS total,
                SUM(CASE WHEN strategy_executions.status = "planned"   THEN 1 ELSE 0 END) AS planned_count,
                SUM(CASE WHEN strategy_executions.status = "open"      THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN strategy_executions.status = "closed"    THEN 1 ELSE 0 END) AS closed_count,
                SUM(CASE WHEN strategy_executions.status = "cancelled" THEN 1 ELSE 0 END) AS cancelled_count,
                SUM(CASE WHEN strategy_executions.status = "abandoned" THEN 1 ELSE 0 END) AS abandoned_count,
                SUM(CASE WHEN strategy_executions.status = "closed" AND strategy_executions.realized_pnl > 0 THEN 1 ELSE 0 END) AS winners,
                SUM(CASE WHEN strategy_executions.status = "closed" AND strategy_executions.realized_pnl < 0 THEN 1 ELSE 0 END) AS losers,
                COALESCE(SUM(CASE WHEN strategy_executions.status = "closed" THEN strategy_executions.realized_pnl ELSE 0 END), 0) AS total_pnl,
                COALESCE(AVG(CASE WHEN strategy_executions.status = "closed" AND strategy_executions.realized_pnl > 0 THEN strategy_executions.realized_pnl ELSE NULL END), 0) AS avg_win,
                COALESCE(AVG(CASE WHEN strategy_executions.status = "closed" AND strategy_executions.realized_pnl < 0 THEN strategy_executions.realized_pnl ELSE NULL END), 0) AS avg_loss,
                COALESCE(MAX(CASE WHEN strategy_executions.status = "closed" THEN strategy_executions.realized_pnl ELSE NULL END), 0) AS best_pnl,
                COALESCE(MIN(CASE WHEN strategy_executions.status = "closed" THEN strategy_executions.realized_pnl ELSE NULL END), 0) AS worst_pnl
            ')
            ->first();

        return [
            'total'      => (int) ($row->total ?? 0),
            'planned'    => (int) ($row->planned_count ?? 0),
            'open'       => (int) ($row->open_count ?? 0),
            'closed'     => (int) ($row->closed_count ?? 0),
            'cancelled'  => (int) ($row->cancelled_count ?? 0),
            'abandoned'  => (int) ($row->abandoned_count ?? 0),
            'winners'    => (int) ($row->winners ?? 0),
            'losers'     => (int) ($row->losers ?? 0),
            'total_pnl'  => (string) ($row->total_pnl ?? '0'),
            'avg_win'    => (string) ($row->avg_win   ?? '0'),
            'avg_loss'   => (string) ($row->avg_loss  ?? '0'),
            'best_pnl'   => (string) ($row->best_pnl  ?? '0'),
            'worst_pnl'  => (string) ($row->worst_pnl ?? '0'),
        ];
    }

    public function operationalStateForStrategy(int $strategyId): StrategyOperationalStateData
    {
        $row = StrategyExecution::query()
            ->join('strategy_versions', 'strategy_executions.strategy_version_id', '=', 'strategy_versions.id')
            ->where('strategy_versions.strategy_id', $strategyId)
            ->selectRaw('
                SUM(CASE WHEN strategy_executions.status = "open"     THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN strategy_executions.status = "planned"  THEN 1 ELSE 0 END) AS planned_count,
                MIN(CASE WHEN strategy_executions.status = "open" THEN strategy_executions.opened_at ELSE NULL END) AS oldest_open_at
            ')
            ->first();

        $needsReview = StrategyExecution::query()
            ->join('strategy_versions', 'strategy_executions.strategy_version_id', '=', 'strategy_versions.id')
            ->leftJoin('execution_reviews', 'execution_reviews.strategy_execution_id', '=', 'strategy_executions.id')
            ->where('strategy_versions.strategy_id', $strategyId)
            ->where('strategy_executions.status', 'closed')
            ->where(function (Builder $q) {
                $q->whereNull('execution_reviews.id')
                    ->orWhereNull('execution_reviews.current_version_id');
            })
            ->count('strategy_executions.id');

        return new StrategyOperationalStateData(
            openCount:        (int) ($row->open_count ?? 0),
            plannedCount:     (int) ($row->planned_count ?? 0),
            oldestOpenAt:     $row->oldest_open_at,
            needsReviewCount: $needsReview,
        );
    }

    public function aggregatesForUser(int $userId, ?ExecutionEnvironment $env = null): array
    {
        $row = StrategyExecution::query()
            ->where('user_id', $userId)
            ->when($env, fn (Builder $q) => $q->where('execution_environment', $env->value))
            ->selectRaw('
                COUNT(*) AS total,
                SUM(CASE WHEN status = "planned"   THEN 1 ELSE 0 END) AS planned_count,
                SUM(CASE WHEN status = "open"      THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN status = "closed"    THEN 1 ELSE 0 END) AS closed_count,
                SUM(CASE WHEN status = "cancelled" THEN 1 ELSE 0 END) AS cancelled_count,
                SUM(CASE WHEN status = "abandoned" THEN 1 ELSE 0 END) AS abandoned_count,
                SUM(CASE WHEN status = "closed" AND realized_pnl > 0 THEN 1 ELSE 0 END) AS winners,
                SUM(CASE WHEN status = "closed" AND realized_pnl < 0 THEN 1 ELSE 0 END) AS losers,
                COALESCE(SUM(CASE WHEN status = "closed" THEN realized_pnl ELSE 0 END), 0) AS total_pnl,
                COALESCE(AVG(CASE WHEN status = "closed" AND realized_pnl > 0 THEN realized_pnl ELSE NULL END), 0) AS avg_win,
                COALESCE(AVG(CASE WHEN status = "closed" AND realized_pnl < 0 THEN realized_pnl ELSE NULL END), 0) AS avg_loss,
                COALESCE(MAX(CASE WHEN status = "closed" THEN realized_pnl ELSE NULL END), 0) AS best_pnl,
                COALESCE(MIN(CASE WHEN status = "closed" THEN realized_pnl ELSE NULL END), 0) AS worst_pnl
            ')
            ->first();

        return [
            'total'      => (int) ($row->total ?? 0),
            'planned'    => (int) ($row->planned_count ?? 0),
            'open'       => (int) ($row->open_count ?? 0),
            'closed'     => (int) ($row->closed_count ?? 0),
            'cancelled'  => (int) ($row->cancelled_count ?? 0),
            'abandoned'  => (int) ($row->abandoned_count ?? 0),
            'winners'    => (int) ($row->winners ?? 0),
            'losers'     => (int) ($row->losers ?? 0),
            'total_pnl'  => (string) ($row->total_pnl ?? '0'),
            'avg_win'    => (string) ($row->avg_win   ?? '0'),
            'avg_loss'   => (string) ($row->avg_loss  ?? '0'),
            'best_pnl'   => (string) ($row->best_pnl  ?? '0'),
            'worst_pnl'  => (string) ($row->worst_pnl ?? '0'),
        ];
    }
}
