<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\MarketRegime;
use App\Domain\Execution\Enums\SessionType;
use App\Domain\Execution\Services\ExecutionService;
use App\Domain\Strategy\Repositories\Contracts\StrategyRepository;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Component;

class PlanExecutionForm extends Component
{
    public ?int $strategy_version_id = null;
    public string $symbol = '';
    public string $market = '';
    public string $direction = 'long';

    public string $execution_environment = 'live';
    public string $session_type = '';
    public string $market_regime = '';

    public ?string $planned_quantity = null;
    public ?string $planned_entry = null;
    public ?string $planned_stop = null;
    public ?string $planned_target = null;

    protected function rules(): array
    {
        return [
            'strategy_version_id'   => ['required', 'integer', 'exists:strategy_versions,id'],
            'symbol'                => ['required', 'string', 'max:32'],
            'market'                => ['required', Rule::enum(Market::class)],
            'direction'             => ['required', Rule::enum(Direction::class)],
            'execution_environment' => ['required', Rule::enum(ExecutionEnvironment::class)],
            'session_type'          => ['nullable', Rule::enum(SessionType::class)],
            'market_regime'         => ['nullable', Rule::enum(MarketRegime::class)],
            'planned_quantity'      => ['nullable', 'numeric', 'gt:0'],
            'planned_entry'         => ['nullable', 'numeric', 'gt:0'],
            'planned_stop'          => ['nullable', 'numeric', 'gt:0'],
            'planned_target'        => ['nullable', 'numeric', 'gt:0'],
        ];
    }

    public function plan(ExecutionService $service): void
    {
        $validated = $this->validate();

        $execution = $service->plan(new ExecutionPlanData(
            userId:               auth()->id(),
            strategyVersionId:    (int) $validated['strategy_version_id'],
            symbol:               strtoupper(trim($validated['symbol'])),
            market:               Market::from($validated['market']),
            direction:            Direction::from($validated['direction']),
            plannedAt:            CarbonImmutable::now(),
            executionEnvironment: ExecutionEnvironment::from($validated['execution_environment']),
            sessionType:          $validated['session_type']  ? SessionType::from($validated['session_type'])   : null,
            marketRegime:         $validated['market_regime'] ? MarketRegime::from($validated['market_regime']) : null,
            plannedQuantity:      $validated['planned_quantity'] ? (string) $validated['planned_quantity'] : null,
            plannedEntry:         $validated['planned_entry']    ? (string) $validated['planned_entry']    : null,
            plannedStop:          $validated['planned_stop']     ? (string) $validated['planned_stop']     : null,
            plannedTarget:        $validated['planned_target']   ? (string) $validated['planned_target']   : null,
        ));

        session()->flash('status', 'Execution planned. Open it when you fill the first leg.');
        $this->redirect(route('executions.show', $execution->id));
    }

    public function render(StrategyRepository $strategies)
    {
        $list = $strategies->listForUser(auth()->id())->load(['versions' => fn ($q) => $q->where('is_active', true)]);

        return view('livewire.executions.plan-execution-form', [
            'strategies' => $list,
            'markets'    => Market::cases(),
            'directions' => Direction::cases(),
            'envs'       => ExecutionEnvironment::cases(),
            'sessions'   => SessionType::cases(),
            'regimes'    => MarketRegime::cases(),
        ]);
    }
}
