<?php

namespace App\Domain\Preparation\Repositories\Eloquent;

use App\Domain\Preparation\DTOs\ChecklistData;
use App\Domain\Preparation\DTOs\DailyPreparationData;
use App\Domain\Preparation\DTOs\ScenarioData;
use App\Domain\Preparation\DTOs\TradePlanData;
use App\Domain\Preparation\Models\DailyPreparation;
use App\Domain\Preparation\Models\ExecutionChecklist;
use App\Domain\Preparation\Models\TradePlan;
use App\Domain\Preparation\Models\TradePlanScenario;
use App\Domain\Preparation\Repositories\Contracts\PreparationRepository;
use Illuminate\Support\Collection;

final class EloquentPreparationRepository implements PreparationRepository
{
    public function findForDate(int $userId, string $prepDate): ?DailyPreparation
    {
        return DailyPreparation::query()
            ->where('user_id', $userId)
            ->whereDate('prep_date', $prepDate)
            ->first();
    }

    public function upsertPreparation(DailyPreparationData $data): DailyPreparation
    {
        $attributes = $data->toArray();

        return DailyPreparation::query()->updateOrCreate(
            ['user_id' => $data->userId, 'prep_date' => $data->prepDate],
            $attributes,
        );
    }

    public function withTree(DailyPreparation $preparation): DailyPreparation
    {
        return $preparation->load([
            'tradePlans.scenarios',
            'tradePlans.strategyVersion.strategy',
            'tradePlans.executions',
        ]);
    }

    public function findPlanForUser(int $id, int $userId): ?TradePlan
    {
        return TradePlan::query()
            ->where('id', $id)
            ->where('user_id', $userId)
            ->first();
    }

    public function recentPlansForUser(int $userId, int $limit = 30): Collection
    {
        return TradePlan::query()
            ->where('user_id', $userId)
            ->with(['dailyPreparation', 'scenarios'])
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }

    public function createPlan(TradePlanData $data): TradePlan
    {
        return TradePlan::create($data->toArray());
    }

    public function updatePlan(TradePlan $plan, array $attributes): TradePlan
    {
        $plan->fill($attributes);
        $plan->save();

        return $plan->refresh();
    }

    public function deletePlan(TradePlan $plan): void
    {
        $plan->delete();
    }

    public function findScenarioForUser(int $id, int $userId): ?TradePlanScenario
    {
        return TradePlanScenario::query()
            ->where('id', $id)
            ->where('user_id', $userId)
            ->first();
    }

    public function createScenario(ScenarioData $data): TradePlanScenario
    {
        return TradePlanScenario::create($data->toArray());
    }

    public function updateScenario(TradePlanScenario $scenario, array $attributes): TradePlanScenario
    {
        $scenario->fill($attributes);
        $scenario->save();

        return $scenario->refresh();
    }

    public function deleteScenario(TradePlanScenario $scenario): void
    {
        $scenario->delete();
    }

    public function findChecklistForExecution(int $executionId, int $userId): ?ExecutionChecklist
    {
        return ExecutionChecklist::query()
            ->where('strategy_execution_id', $executionId)
            ->where('user_id', $userId)
            ->first();
    }

    public function upsertChecklist(ChecklistData $data): ExecutionChecklist
    {
        return ExecutionChecklist::query()->updateOrCreate(
            ['strategy_execution_id' => $data->strategyExecutionId, 'user_id' => $data->userId],
            $data->toArray(),
        );
    }
}
