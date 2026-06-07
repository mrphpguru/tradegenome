<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\MarketRegime;
use App\Domain\Execution\Enums\SessionType;
use App\Domain\Execution\Services\ExecutionService;
use App\Domain\Preparation\Repositories\Contracts\PreparationRepository;
use App\Domain\Strategy\Repositories\Contracts\StrategyRepository;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;

class PlanExecutionForm extends Component
{
    /** Trade plan this execution is taken against, deep-linkable as ?plan=. */
    #[Url(as: 'plan')]
    public ?int $trade_plan_id = null;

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

    public function mount(): void
    {
        if ($this->trade_plan_id !== null) {
            $this->applyPlan($this->trade_plan_id);
        }
    }

    /** Picker change — prefill the form from the chosen plan. */
    public function updatedTradePlanId(): void
    {
        if ($this->trade_plan_id === null || $this->trade_plan_id === '') {
            $this->trade_plan_id = null;
            return;
        }

        $this->applyPlan((int) $this->trade_plan_id);
    }

    /**
     * Pre-fill instrument / strategy / levels from a plan the trader already
     * wrote this morning. Scoped to the current user; a foreign or missing id
     * silently clears the link rather than leaking another user's plan.
     */
    private function applyPlan(int $planId): void
    {
        $plan = app(PreparationRepository::class)->findPlanForUser($planId, auth()->id());

        if ($plan === null) {
            $this->trade_plan_id = null;
            return;
        }

        $this->trade_plan_id = $plan->id;
        $this->symbol = $plan->symbol;
        $this->market = $plan->market?->value ?? $this->market;

        if ($plan->strategy_version_id !== null) {
            $this->strategy_version_id = $plan->strategy_version_id;
        }

        // Carry the first scenario that carries price levels into the plan box.
        $scenario = $plan->scenarios->first(fn ($s) => $s->entry !== null);
        if ($scenario !== null) {
            $this->planned_entry  = $this->trimDecimal($scenario->entry);
            $this->planned_stop   = $this->trimDecimal($scenario->stop);
            $this->planned_target = $this->trimDecimal($scenario->target);
            if ($scenario->planned_quantity !== null) {
                $this->planned_quantity = $this->trimDecimal($scenario->planned_quantity);
            }
        }
    }

    private function trimDecimal(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    protected function rules(): array
    {
        return [
            'trade_plan_id'         => ['nullable', 'integer'],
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

    public function plan(ExecutionService $service, PreparationRepository $plans): void
    {
        $validated = $this->validate();

        // Re-resolve ownership server-side — never trust the bound id.
        $tradePlanId = null;
        if (! empty($validated['trade_plan_id'])) {
            $tradePlanId = $plans->findPlanForUser((int) $validated['trade_plan_id'], auth()->id())?->id;
        }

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
            tradePlanId:          $tradePlanId,
        ));

        session()->flash('status', 'Execution planned. Open it when you fill the first leg.');
        $this->redirect(route('executions.show', $execution->id));
    }

    public function render(StrategyRepository $strategies, PreparationRepository $plans)
    {
        $list = $strategies->listForUser(auth()->id())->load(['versions' => fn ($q) => $q->where('is_active', true)]);

        return view('livewire.executions.plan-execution-form', [
            'strategies' => $list,
            'markets'    => Market::cases(),
            'directions' => Direction::cases(),
            'envs'       => ExecutionEnvironment::cases(),
            'sessions'   => SessionType::cases(),
            'regimes'    => MarketRegime::cases(),
            'tradePlans' => $plans->recentPlansForUser(auth()->id()),
        ]);
    }
}
