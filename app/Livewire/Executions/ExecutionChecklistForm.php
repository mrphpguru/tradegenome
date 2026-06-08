<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Preparation\DTOs\ChecklistData;
use App\Domain\Preparation\Models\ExecutionChecklist;
use App\Domain\Preparation\Repositories\Contracts\PreparationRepository;
use App\Domain\Preparation\Services\PreparationService;
use Livewire\Component;

/**
 * DL-3 — pre-trade checklist for a single execution. Self-contained: loads
 * and saves its own row (scoped to the owner), auto-persists on each toggle,
 * and reports a live readiness score. Embedded per execution in the cockpit.
 */
class ExecutionChecklistForm extends Component
{
    public int $executionId;
    public bool $authorized = false;
    public string $symbol = '';

    public bool $bias_confirmed = false;
    public bool $trend_confirmed = false;
    public bool $liquidity_identified = false;
    public bool $risk_calculated = false;
    public bool $position_size_valid = false;
    public string $notes = '';

    public function mount(int $executionId): void
    {
        $this->executionId = $executionId;

        $execution = StrategyExecution::query()
            ->where('id', $executionId)
            ->where('user_id', auth()->id())
            ->first();

        if ($execution === null) {
            return;
        }

        $this->authorized = true;
        $this->symbol = (string) $execution->symbol;

        $checklist = app(PreparationRepository::class)->findChecklistForExecution($executionId, auth()->id());
        if ($checklist !== null) {
            foreach (array_keys(ExecutionChecklist::ITEMS) as $key) {
                $this->{$key} = (bool) $checklist->{$key};
            }
            $this->notes = (string) $checklist->notes;
        }
    }

    /** Auto-save whenever a checklist field changes. */
    public function updated(string $property): void
    {
        if (! $this->authorized) {
            return;
        }

        $fields = array_merge(array_keys(ExecutionChecklist::ITEMS), ['notes']);
        if (! in_array($property, $fields, true)) {
            return;
        }

        app(PreparationService::class)->saveChecklist(new ChecklistData(
            userId:              auth()->id(),
            strategyExecutionId: $this->executionId,
            biasConfirmed:       $this->bias_confirmed,
            trendConfirmed:      $this->trend_confirmed,
            liquidityIdentified: $this->liquidity_identified,
            riskCalculated:      $this->risk_calculated,
            positionSizeValid:   $this->position_size_valid,
            notes:               $this->notes === '' ? null : $this->notes,
        ));
    }

    public function readiness(): int
    {
        $checked = collect(array_keys(ExecutionChecklist::ITEMS))
            ->filter(fn (string $key) => (bool) $this->{$key})
            ->count();

        return (int) floor($checked * 100 / count(ExecutionChecklist::ITEMS));
    }

    public function render()
    {
        return view('livewire.executions.execution-checklist-form', [
            'items'     => ExecutionChecklist::ITEMS,
            'readiness' => $this->readiness(),
        ]);
    }
}
