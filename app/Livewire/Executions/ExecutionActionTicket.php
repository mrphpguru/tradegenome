<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\DTOs\AddLegData;
use App\Domain\Execution\DTOs\CloseExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Exceptions\InvalidExecutionStateTransition;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Services\ExecutionService;
use App\Domain\WorkflowEvents\Services\WorkflowEventRecorder;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Inline action ticket: one shared input row + three verb buttons.
 *
 * Scale-In, Partial Exit, and Close Remaining all share quantity + price + time
 * + fees + notes. Close Remaining ignores the quantity input and closes the
 * remaining open size as a single exit leg via ExecutionService::close().
 *
 * Abandon is exposed as a small de-emphasised link beneath the ticket.
 */
class ExecutionActionTicket extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $executionId;

    /** Pre-rendered hint shown on the Close Remaining button, e.g. "1.5". */
    #[Locked]
    public string $openQuantityHint = '';

    public string $quantity = '';
    public string $price = '';
    public string $executed_at = '';
    public ?string $fees = null;
    public ?string $notes = null;

    public function mount(StrategyExecution $execution, string $openQuantityHint = ''): void
    {
        $this->executionId = $execution->id;
        $this->executed_at = now()->format('Y-m-d\TH:i');
        $this->openQuantityHint = $openQuantityHint;
    }

    public function scaleIn(ExecutionService $service, StrategyExecutionRepository $repo): void
    {
        $validated = $this->validate([
            'quantity'    => ['required', 'numeric', 'gt:0'],
            'price'       => ['required', 'numeric', 'gt:0'],
            'executed_at' => ['required', 'date', 'before_or_equal:now'],
            'fees'        => ['nullable', 'numeric', 'gte:0'],
            'notes'       => ['nullable', 'string', 'max:255'],
        ]);

        $execution = $this->resolveExecution($repo);

        try {
            $service->addLeg($execution, new AddLegData(
                kind:       LegKind::ScaleIn,
                side:       $execution->direction === Direction::Long ? LegSide::Buy : LegSide::Sell,
                quantity:   (string) $validated['quantity'],
                price:      (string) $validated['price'],
                executedAt: CarbonImmutable::parse($validated['executed_at']),
                fees:       $this->normalizedFees($validated['fees']),
                notes:      $validated['notes'] ?: null,
            ));
        } catch (InvalidExecutionStateTransition | DomainException $e) {
            $this->recordFailure('scale_in', $e, 'quantity');
            $this->addError('quantity', $e->getMessage());

            return;
        }

        session()->flash('status', 'Scale-in recorded.');
        $this->redirect(route('executions.show', $this->executionId));
    }

    public function partialExit(ExecutionService $service, StrategyExecutionRepository $repo): void
    {
        $validated = $this->validate([
            'quantity'    => ['required', 'numeric', 'gt:0'],
            'price'       => ['required', 'numeric', 'gt:0'],
            'executed_at' => ['required', 'date', 'before_or_equal:now'],
            'fees'        => ['nullable', 'numeric', 'gte:0'],
            'notes'       => ['nullable', 'string', 'max:255'],
        ]);

        $execution = $this->resolveExecution($repo);

        try {
            $service->addLeg($execution, new AddLegData(
                kind:       LegKind::PartialExit,
                side:       $execution->direction === Direction::Long ? LegSide::Sell : LegSide::Buy,
                quantity:   (string) $validated['quantity'],
                price:      (string) $validated['price'],
                executedAt: CarbonImmutable::parse($validated['executed_at']),
                fees:       $this->normalizedFees($validated['fees']),
                notes:      $validated['notes'] ?: null,
            ));
        } catch (InvalidExecutionStateTransition | DomainException $e) {
            $this->recordFailure('partial_exit', $e, 'quantity');
            $this->addError('quantity', $e->getMessage());

            return;
        }

        session()->flash('status', 'Partial exit recorded.');
        $this->redirect(route('executions.show', $this->executionId));
    }

    public function closeRemaining(ExecutionService $service, StrategyExecutionRepository $repo): void
    {
        // Close Remaining intentionally ignores the quantity input — it always
        // closes whatever is left open at the given price.
        $validated = $this->validate([
            'price'       => ['required', 'numeric', 'gt:0'],
            'executed_at' => ['required', 'date', 'before_or_equal:now'],
            'fees'        => ['nullable', 'numeric', 'gte:0'],
            'notes'       => ['nullable', 'string', 'max:255'],
        ]);

        $execution = $this->resolveExecution($repo);

        try {
            $service->close($execution, new CloseExecutionData(
                price:      (string) $validated['price'],
                executedAt: CarbonImmutable::parse($validated['executed_at']),
                kind:       LegKind::Exit,
                fees:       $this->normalizedFees($validated['fees']),
                notes:      $validated['notes'] ?: null,
            ));
        } catch (InvalidExecutionStateTransition | DomainException $e) {
            $this->recordFailure('close_remaining', $e, 'price');
            $this->addError('price', $e->getMessage());

            return;
        }

        session()->flash('status', 'Execution closed.');
        $this->redirect(route('executions.show', $this->executionId));
    }

    public function abandonExecution(ExecutionService $service, StrategyExecutionRepository $repo): void
    {
        $execution = $this->resolveExecution($repo);

        try {
            $service->abandon($execution);
        } catch (InvalidExecutionStateTransition $e) {
            $this->recordFailure('abandon', $e, 'price');
            $this->addError('price', $e->getMessage());

            return;
        }

        session()->flash('status', 'Execution abandoned.');
        $this->redirect(route('executions.show', $this->executionId));
    }

    public function render()
    {
        return view('livewire.executions.execution-action-ticket');
    }

    private function resolveExecution(StrategyExecutionRepository $repo): StrategyExecution
    {
        $execution = $repo->findForUser($this->executionId, auth()->id());
        abort_if($execution === null, 404);
        $this->authorize('update', $execution);

        return $execution;
    }

    private function normalizedFees(mixed $fees): ?string
    {
        return $fees !== null && $fees !== '' ? (string) $fees : null;
    }

    private function recordFailure(string $verb, \Throwable $e, string $field): void
    {
        app(WorkflowEventRecorder::class)->record(
            'execution.action_failed',
            auth()->id(),
            null,
            [
                'verb'             => $verb,
                'error'            => class_basename($e),
                'field'            => $field,
                'execution_id'     => $this->executionId,
            ],
        );
    }
}
