<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\DTOs\CloseExecutionData;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Exceptions\InvalidExecutionStateTransition;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Services\ExecutionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class CloseExecutionForm extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $executionId;

    public string $price = '';
    public string $executed_at = '';
    public string $kind = 'exit';
    public ?string $fees = null;
    public ?string $notes = null;

    public function mount(StrategyExecution $execution): void
    {
        $this->executionId = $execution->id;
        $this->executed_at = now()->format('Y-m-d\TH:i');
    }

    protected function rules(): array
    {
        return [
            'price'       => ['required', 'numeric', 'gt:0'],
            'executed_at' => ['required', 'date', 'before_or_equal:now'],
            'kind'        => ['required', Rule::in([LegKind::Exit->value, LegKind::Stop->value, LegKind::Target->value])],
            'fees'        => ['nullable', 'numeric', 'gte:0'],
            'notes'       => ['nullable', 'string', 'max:255'],
        ];
    }

    public function close(ExecutionService $service, StrategyExecutionRepository $repo): void
    {
        $validated = $this->validate();

        $execution = $repo->findForUser($this->executionId, auth()->id());
        abort_if($execution === null, 404);
        $this->authorize('update', $execution);

        try {
            $service->close($execution, new CloseExecutionData(
                price:       (string) $validated['price'],
                executedAt:  CarbonImmutable::parse($validated['executed_at']),
                kind:        LegKind::from($validated['kind']),
                fees:        $validated['fees'] !== null && $validated['fees'] !== '' ? (string) $validated['fees'] : null,
                notes:       $validated['notes'] ?: null,
            ));
        } catch (InvalidExecutionStateTransition $e) {
            $this->addError('price', $e->getMessage());

            return;
        }

        session()->flash('status', 'Execution closed.');
        $this->redirect(route('executions.show', $this->executionId));
    }

    public function abandonExecution(ExecutionService $service, StrategyExecutionRepository $repo): void
    {
        $execution = $repo->findForUser($this->executionId, auth()->id());
        abort_if($execution === null, 404);
        $this->authorize('update', $execution);

        try {
            $service->abandon($execution);
        } catch (InvalidExecutionStateTransition $e) {
            $this->addError('price', $e->getMessage());

            return;
        }

        session()->flash('status', 'Execution abandoned.');
        $this->redirect(route('executions.show', $this->executionId));
    }

    public function render()
    {
        return view('livewire.executions.close-execution-form');
    }
}
