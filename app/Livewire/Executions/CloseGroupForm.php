<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\DTOs\CloseExecutionData;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Exceptions\InvalidExecutionStateTransition;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Services\ExecutionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;

class CloseGroupForm extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $groupId;

    // e.g. [ executionId => ['price' => '', 'fees' => ''] ]
    public array $closes = [];

    public string $executed_at = '';
    
    public bool $isOpen = false; // toggle for form visibility

    public function mount(ExecutionGroup $group): void
    {
        $this->groupId = $group->id;
        $this->executed_at = now()->format('Y-m-d\TH:i');

        $openExecutions = $group->executions->where('status', ExecutionStatus::Open);
        foreach ($openExecutions as $execution) {
            $this->closes[$execution->id] = [
                'selected' => true,
                'price' => '',
                'fees' => '',
            ];
        }
    }

    protected function rules(): array
    {
        return [
            'executed_at' => ['required', 'date', 'before_or_equal:now'],
            'closes.*.selected' => ['required', 'boolean'],
            'closes.*.price' => ['required_if:closes.*.selected,true', 'nullable', 'numeric', 'gt:0'],
            'closes.*.fees'  => ['nullable', 'numeric', 'gte:0'],
        ];
    }
    
    protected function messages(): array
    {
        return [
            'closes.*.price.required' => 'Exit price is required.',
            'closes.*.price.numeric' => 'Must be a number.',
            'closes.*.price.gt' => 'Must be > 0.',
        ];
    }

    public function closeAll(ExecutionService $service, StrategyExecutionRepository $repo): void
    {
        $validated = $this->validate();

        $group = ExecutionGroup::with('executions')->findOrFail($this->groupId);
        $this->authorize('update', $group);

        $executedAt = CarbonImmutable::parse($validated['executed_at']);

        try {
            DB::transaction(function () use ($group, $service, $validated, $executedAt) {
                $processedAny = false;
                foreach ($validated['closes'] as $executionId => $data) {
                    if (empty($data['selected'])) {
                        continue;
                    }
                    $processedAny = true;
                    $execution = $group->executions->firstWhere('id', $executionId);
                    if ($execution && $execution->status === ExecutionStatus::Open) {
                        $service->close($execution, new CloseExecutionData(
                            price:       (string) $data['price'],
                            executedAt:  $executedAt,
                            kind:        LegKind::Exit,
                            fees:        !empty($data['fees']) ? (string) $data['fees'] : null,
                        ));
                    }
                }
                
                if (!$processedAny) {
                    throw new InvalidExecutionStateTransition('Please select at least one leg to close.');
                }
            });
        } catch (InvalidExecutionStateTransition $e) {
            $this->addError('executed_at', 'Failed to close: ' . $e->getMessage());
            return;
        }

        session()->flash('status', 'Open legs have been closed.');
        $this->redirect(route('groups.show', $this->groupId));
    }

    public function render()
    {
        $group = ExecutionGroup::with('executions')->findOrFail($this->groupId);
        $openExecutions = $group->executions->where('status', ExecutionStatus::Open);

        return view('livewire.executions.close-group-form', [
            'openExecutions' => $openExecutions,
        ]);
    }
}
