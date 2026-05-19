<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Exceptions\InvalidExecutionStateTransition;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Services\ExecutionService;
use App\Domain\WorkflowEvents\Services\WorkflowEventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

class OpenExecutionForm extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $executionId;

    public string $quantity = '';
    public string $price = '';
    public string $executed_at = '';
    public ?string $fees = null;
    public ?string $notes = null;

    public function mount(StrategyExecution $execution): void
    {
        $this->executionId = $execution->id;
        $this->executed_at = now()->format('Y-m-d\TH:i');
        if ($execution->planned_quantity !== null) {
            $this->quantity = (string) $execution->planned_quantity;
        }
        if ($execution->planned_entry !== null) {
            $this->price = (string) $execution->planned_entry;
        }
    }

    protected function rules(): array
    {
        return [
            'quantity'    => ['required', 'numeric', 'gt:0'],
            'price'       => ['required', 'numeric', 'gt:0'],
            'executed_at' => ['required', 'date', 'before_or_equal:now'],
            'fees'        => ['nullable', 'numeric', 'gte:0'],
            'notes'       => ['nullable', 'string', 'max:255'],
        ];
    }

    public function open(ExecutionService $service, StrategyExecutionRepository $repo): void
    {
        $validated = $this->validate();

        $execution = $repo->findForUser($this->executionId, auth()->id());
        abort_if($execution === null, 404);
        $this->authorize('update', $execution);

        try {
            $service->open($execution, new OpenExecutionData(
                quantity:    (string) $validated['quantity'],
                price:       (string) $validated['price'],
                executedAt:  CarbonImmutable::parse($validated['executed_at']),
                fees:        $validated['fees'] !== null && $validated['fees'] !== '' ? (string) $validated['fees'] : null,
                notes:       $validated['notes'] ?: null,
            ));
        } catch (InvalidExecutionStateTransition $e) {
            app(WorkflowEventRecorder::class)->record('execution.action_failed', auth()->id(), null, [
                'verb' => 'open', 'error' => class_basename($e), 'field' => 'quantity', 'execution_id' => $this->executionId,
            ]);
            $this->addError('quantity', $e->getMessage());

            return;
        }

        session()->flash('status', 'Execution opened.');
        $this->redirect(route('executions.show', $this->executionId));
    }

    public function cancelExecution(ExecutionService $service, StrategyExecutionRepository $repo): void
    {
        $execution = $repo->findForUser($this->executionId, auth()->id());
        abort_if($execution === null, 404);
        $this->authorize('update', $execution);

        try {
            $service->cancel($execution);
        } catch (InvalidExecutionStateTransition $e) {
            app(WorkflowEventRecorder::class)->record('execution.action_failed', auth()->id(), null, [
                'verb' => 'cancel', 'error' => class_basename($e), 'field' => 'quantity', 'execution_id' => $this->executionId,
            ]);
            $this->addError('quantity', $e->getMessage());

            return;
        }

        session()->flash('status', 'Execution cancelled.');
        $this->redirect(route('executions.show', $this->executionId));
    }

    public function render()
    {
        return view('livewire.executions.open-execution-form');
    }
}
