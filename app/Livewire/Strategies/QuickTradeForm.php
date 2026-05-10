<?php

namespace App\Livewire\Strategies;

use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\MarketRegime;
use App\Domain\Execution\Enums\SessionType;
use App\Domain\Execution\Services\ExecutionService;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Trader-facing one-form: log a trade under a strategy.
 *
 * Picks the active strategy_version automatically. Defaults environment=Live.
 * Submit creates execution AND opens entry leg in one transaction.
 *
 * Advanced toggle exposes session/regime/environment + "save as plan only".
 */
class QuickTradeForm extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $strategyId;

    public bool $expanded = false;
    public bool $advanced = false;

    // Required
    public string $symbol = '';
    public string $direction = 'long';
    public string $quantity = '';
    public string $entry_price = '';

    // Optional
    public ?string $stop_loss = null;
    public ?string $take_profit = null;
    public ?string $notes = null;

    // Advanced
    public string $market = 'other';
    public string $execution_environment = 'live';
    public string $session_type = '';
    public string $market_regime = '';
    public bool $plan_only = false;

    public function mount(Strategy $strategy): void
    {
        $this->strategyId = $strategy->id;
    }

    public function toggle(): void
    {
        $this->expanded = ! $this->expanded;
    }

    public function toggleAdvanced(): void
    {
        $this->advanced = ! $this->advanced;
    }

    protected function rules(): array
    {
        return [
            'symbol'                => ['required', 'string', 'max:32'],
            'direction'             => ['required', Rule::enum(Direction::class)],
            'quantity'              => ['required', 'numeric', 'gt:0'],
            'entry_price'           => ['required', 'numeric', 'gt:0'],
            'stop_loss'             => ['nullable', 'numeric', 'gt:0'],
            'take_profit'           => ['nullable', 'numeric', 'gt:0'],
            'notes'                 => ['nullable', 'string', 'max:2000'],
            'market'                => ['required', Rule::enum(Market::class)],
            'execution_environment' => ['required', Rule::enum(ExecutionEnvironment::class)],
            'session_type'          => ['nullable', Rule::enum(SessionType::class)],
            'market_regime'         => ['nullable', Rule::enum(MarketRegime::class)],
            'plan_only'             => ['boolean'],
        ];
    }

    public function logTrade(ExecutionService $service): void
    {
        $validated = $this->validate();

        $strategy = Strategy::with(['versions' => fn ($q) => $q->where('is_active', true)])
            ->findOrFail($this->strategyId);
        $this->authorize('view', $strategy);

        $activeVersion = $strategy->versions->first();
        if ($activeVersion === null) {
            $this->addError('symbol', 'This strategy has no active version. Publish one before logging trades.');

            return;
        }

        $now = CarbonImmutable::now();

        $planData = new ExecutionPlanData(
            userId:               auth()->id(),
            strategyVersionId:    $activeVersion->id,
            symbol:               strtoupper(trim($validated['symbol'])),
            market:               Market::from($validated['market']),
            direction:            Direction::from($validated['direction']),
            plannedAt:            $now,
            executionEnvironment: ExecutionEnvironment::from($validated['execution_environment']),
            sessionType:          $validated['session_type']  ? SessionType::from($validated['session_type'])   : null,
            marketRegime:         $validated['market_regime'] ? MarketRegime::from($validated['market_regime']) : null,
            plannedQuantity:      (string) $validated['quantity'],
            plannedEntry:         (string) $validated['entry_price'],
            plannedStop:          $validated['stop_loss']   ? (string) $validated['stop_loss']   : null,
            plannedTarget:        $validated['take_profit'] ? (string) $validated['take_profit'] : null,
        );

        if ($validated['plan_only'] ?? false) {
            $service->plan($planData);
            session()->flash('status', 'Trade saved as planned. Open it from the trade detail when filled.');
        } else {
            $service->recordTrade($planData, new OpenExecutionData(
                quantity:   (string) $validated['quantity'],
                price:      (string) $validated['entry_price'],
                executedAt: $now,
                notes:      $validated['notes'] ?: null,
            ));
            session()->flash('status', 'Trade logged.');
        }

        $this->redirect(route('strategies.show', $this->strategyId));
    }

    public function render()
    {
        return view('livewire.strategies.quick-trade-form', [
            'directions' => Direction::cases(),
            'markets'    => Market::cases(),
            'envs'       => ExecutionEnvironment::cases(),
            'sessions'   => SessionType::cases(),
            'regimes'    => MarketRegime::cases(),
        ]);
    }
}
