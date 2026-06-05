<?php

namespace App\Domain\Execution\Repositories\Contracts;

use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\StrategyOperationalStateData;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface StrategyExecutionRepository
{
    public function create(ExecutionPlanData $data, ExecutionStatus $status): StrategyExecution;

    public function update(StrategyExecution $execution, array $attributes): StrategyExecution;

    public function findById(int $id): ?StrategyExecution;

    public function findForUser(int $id, int $userId): ?StrategyExecution;

    public function listForUser(int $userId, int $perPage = 25, array $filters = []): LengthAwarePaginator;

    public function recentForUser(int $userId, int $limit = 5, ?ExecutionEnvironment $env = null): Collection;

    public function countForUserByStatus(int $userId, ExecutionStatus $status, ?ExecutionEnvironment $env = null): int;

    /**
     * @return array{
     *   total:int, planned:int, open:int, closed:int, cancelled:int, abandoned:int,
     *   winners:int, losers:int,
     *   total_pnl:string, avg_win:string, avg_loss:string,
     *   best_pnl:string, worst_pnl:string,
     * }
     */
    public function aggregatesForUser(int $userId, ?ExecutionEnvironment $env = null): array;

    public function recentForStrategy(int $strategyId, int $limit = 10): Collection;

    /**
     * Same shape as aggregatesForUser, but scoped to a single strategy
     * (joins through strategy_versions).
     *
     * @return array{
     *   total:int, planned:int, open:int, closed:int, cancelled:int, abandoned:int,
     *   winners:int, losers:int,
     *   total_pnl:string, avg_win:string, avg_loss:string,
     *   best_pnl:string, worst_pnl:string,
     * }
     */
    public function aggregatesForStrategy(int $strategyId, ?ExecutionEnvironment $env = null): array;

    public function operationalStateForStrategy(int $strategyId): StrategyOperationalStateData;
}
