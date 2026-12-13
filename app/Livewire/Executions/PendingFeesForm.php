<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Services\TradeTicketService;
use InvalidArgumentException;
use Livewire\Component;

/**
 * Fills captured from the Sentinel trade ticket before the broker showed the fee (fees_pending): the trader enters the
 * actual fee of each one here; the trade's P&L / R are replayed with it. Hidden when no fill is pending.
 */
class PendingFeesForm extends Component
{
    public int $executionId;

    /** @var array<int, string> leg id => fee typed */
    public array $fees = [];

    public function mount(StrategyExecution $execution): void
    {
        $this->executionId = $execution->id;
    }

    public function save(int $legId, TradeTicketService $ticket): void
    {
        $execution = StrategyExecution::query()->whereKey($this->executionId)->where('user_id', auth()->id())->firstOrFail();
        $this->authorize('update', $execution);
        $leg = $execution->legs()->whereKey($legId)->firstOrFail();
        $this->validate(["fees.$legId" => ['required', 'numeric', 'gte:0']], ["fees.$legId.required" => 'Enter the actual fee (0 if none).']);
        try {
            $ticket->setFee($leg, (string) $this->fees[$legId]);
        } catch (InvalidArgumentException $e) {
            $this->addError("fees.$legId", $e->getMessage());

            return;
        }
        unset($this->fees[$legId]);
        $this->dispatch('$refresh');
        $this->redirect(route('executions.show', $execution->id));
    }

    public function render()
    {
        $execution = StrategyExecution::query()->whereKey($this->executionId)->where('user_id', auth()->id())->firstOrFail();

        return view('livewire.executions.pending-fees-form', [
            'execution' => $execution,
            'pending' => $execution->legs()->where('fees_pending', true)->orderBy('executed_at')->get(),
        ]);
    }
}
