<?php

namespace App\Domain\Preparation\Repositories\Contracts;

use App\Domain\Preparation\DTOs\ChecklistData;
use App\Domain\Preparation\DTOs\DailyPreparationData;
use App\Domain\Preparation\DTOs\ScenarioData;
use App\Domain\Preparation\DTOs\TradePlanData;
use App\Domain\Preparation\Models\DailyPreparation;
use App\Domain\Preparation\Models\ExecutionChecklist;
use App\Domain\Preparation\Models\TradePlan;
use App\Domain\Preparation\Models\TradePlanScenario;
use Illuminate\Support\Collection;

/**
 * Single data-access seam for the Preparation context. Every method scopes
 * by user_id (single-tenant invariant). Livewire never touches Eloquent
 * directly — it speaks only to this contract.
 */
interface PreparationRepository
{
    public function findForDate(int $userId, string $prepDate): ?DailyPreparation;

    /** Create or update the prep row for (user, date). Idempotent by that key. */
    public function upsertPreparation(DailyPreparationData $data): DailyPreparation;

    /** Eager-load the plan/scenario tree for rendering. */
    public function withTree(DailyPreparation $preparation): DailyPreparation;

    public function findPlanForUser(int $id, int $userId): ?TradePlan;

    /**
     * Recent plans for the picker on the plan-execution form, newest first,
     * each with its parent preparation loaded for the date label.
     *
     * @return Collection<int, TradePlan>
     */
    public function recentPlansForUser(int $userId, int $limit = 30): Collection;

    public function createPlan(TradePlanData $data): TradePlan;

    public function updatePlan(TradePlan $plan, array $attributes): TradePlan;

    public function deletePlan(TradePlan $plan): void;

    public function findScenarioForUser(int $id, int $userId): ?TradePlanScenario;

    public function createScenario(ScenarioData $data): TradePlanScenario;

    public function updateScenario(TradePlanScenario $scenario, array $attributes): TradePlanScenario;

    public function deleteScenario(TradePlanScenario $scenario): void;

    public function findChecklistForExecution(int $executionId, int $userId): ?ExecutionChecklist;

    /** Create or update the checklist for an execution. Idempotent by execution. */
    public function upsertChecklist(ChecklistData $data): ExecutionChecklist;
}
