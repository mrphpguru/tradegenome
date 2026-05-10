<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Services\ExecutionService;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Inline form on the execution detail page that plans a sibling execution
 * under the same group as $sourceExecutionId — auto-creating the group on first use.
 *
 * Visible only when the source is in `planned` or `open` status.
 */
class AddLinkedExecutionForm extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $sourceExecutionId;

    public bool $expanded = false;

    public string $symbol = '';
    public string $market = '';
    public string $direction = 'long';
    public ?string $planned_quantity = null;
    public ?string $planned_entry = null;
    public ?string $planned_stop = null;
    public ?string $planned_target = null;

    public function mount(StrategyExecution $execution): void
    {
        $this->sourceExecutionId = $execution->id;
        $this->market            = $execution->market->value;
    }

    public function toggle(): void
    {
        $this->expanded = ! $this->expanded;
    }

    protected function rules(): array
    {
        return [
            'symbol'           => ['required', 'string', 'max:32'],
            'market'           => ['required', Rule::enum(Market::class)],
            'direction'        => ['required', Rule::enum(Direction::class)],
            'planned_quantity' => ['nullable', 'numeric', 'gt:0'],
            'planned_entry'    => ['nullable', 'numeric', 'gt:0'],
            'planned_stop'     => ['nullable', 'numeric', 'gt:0'],
            'planned_target'   => ['nullable', 'numeric', 'gt:0'],
        ];
    }

    public function add(ExecutionService $service, StrategyExecutionRepository $repo): void
    {
        $validated = $this->validate();

        $source = $repo->findForUser($this->sourceExecutionId, auth()->id());
        abort_if($source === null, 404);
        $this->authorize('update', $source);

        $sibling = $service->addLinkedExecution($source, new ExecutionPlanData(
            userId:            $source->user_id,
            strategyVersionId: $source->strategy_version_id,
            symbol:            strtoupper(trim($validated['symbol'])),
            market:            Market::from($validated['market']),
            direction:         Direction::from($validated['direction']),
            plannedAt:         CarbonImmutable::now(),
            executionEnvironment: $source->execution_environment,
            sessionType:       $source->session_type,
            marketRegime:      $source->market_regime,
            plannedQuantity:   $validated['planned_quantity'] ? (string) $validated['planned_quantity'] : null,
            plannedEntry:      $validated['planned_entry']    ? (string) $validated['planned_entry']    : null,
            plannedStop:       $validated['planned_stop']     ? (string) $validated['planned_stop']     : null,
            plannedTarget:     $validated['planned_target']   ? (string) $validated['planned_target']   : null,
        ));

        session()->flash('status', 'Linked position added to the group.');
        $this->redirect(route('executions.show', $sibling->id));
    }

    public function render()
    {
        return view('livewire.executions.add-linked-execution-form', [
            'markets'    => Market::cases(),
            'directions' => Direction::cases(),
        ]);
    }
}
