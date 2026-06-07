<?php

namespace App\Domain\Preparation\Services;

use App\Domain\Preparation\DTOs\ChecklistData;
use App\Domain\Preparation\DTOs\DailyPreparationData;
use App\Domain\Preparation\DTOs\ScenarioData;
use App\Domain\Preparation\DTOs\TradePlanData;
use App\Domain\Preparation\Models\DailyPreparation;
use App\Domain\Preparation\Models\ExecutionChecklist;
use App\Domain\Preparation\Models\TradePlan;
use App\Domain\Preparation\Models\TradePlanScenario;
use App\Domain\Preparation\Repositories\Contracts\PreparationRepository;

/**
 * Orchestrates writes for the morning-prep + trade-plan surface. Thin wrapper
 * over the repository — there are no multi-step transactions here yet, but
 * keeping the seam means Livewire never reaches into Eloquent and future
 * side-effects (events, instrumentation) have one home.
 */
final class PreparationService
{
    public function __construct(
        private readonly PreparationRepository $repository,
    ) {
    }

    public function findOrStartForDate(int $userId, string $prepDate): DailyPreparation
    {
        $existing = $this->repository->findForDate($userId, $prepDate);
        if ($existing !== null) {
            return $existing;
        }

        return $this->repository->upsertPreparation(
            new DailyPreparationData(userId: $userId, prepDate: $prepDate),
        );
    }

    public function savePreparation(DailyPreparationData $data): DailyPreparation
    {
        return $this->repository->upsertPreparation($data);
    }

    public function addPlan(TradePlanData $data): TradePlan
    {
        return $this->repository->createPlan($data);
    }

    public function updatePlan(TradePlan $plan, array $attributes): TradePlan
    {
        return $this->repository->updatePlan($plan, $attributes);
    }

    public function removePlan(TradePlan $plan): void
    {
        $this->repository->deletePlan($plan);
    }

    public function addScenario(ScenarioData $data): TradePlanScenario
    {
        return $this->repository->createScenario($data);
    }

    public function removeScenario(TradePlanScenario $scenario): void
    {
        $this->repository->deleteScenario($scenario);
    }

    public function saveChecklist(ChecklistData $data): ExecutionChecklist
    {
        return $this->repository->upsertChecklist($data);
    }
}
