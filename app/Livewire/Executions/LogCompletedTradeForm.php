<?php

namespace App\Livewire\Executions;

use App\Domain\Execution\DTOs\CompletedTradeData;
use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Services\ExecutionService;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Repositories\Contracts\StrategyRepository;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Component;

/**
 * Log a completed trade (33_JOURNAL_TRADE_REVIEW.md): the entry fill and every exit fill of a trade that already
 * happened, recorded as one execution with its legs. Times are typed in the trader's timezone and stored as true UTC
 * (time_basis = utc); fees are the broker's actual fees (required, no default); the time the stop was set is unknown
 * (plan_recorded = after_trade). Query parameters prefill the form (the Sentinel viewer's "Log this trade" link).
 */
class LogCompletedTradeForm extends Component
{
    public const CURRENCIES = ['INR', 'USDT'];
    private const LOCAL = 'Y-m-d\TH:i';

    public ?int $strategy_version_id = null;
    public string $symbol = '';
    public string $market = 'crypto';
    public string $currency = 'USDT';
    public string $direction = 'long';
    public string $execution_environment = 'live';
    public ?string $planned_stop = null;
    public ?string $planned_target = null;
    public string $entry_quantity = '';
    public string $entry_price = '';
    public string $entry_at = '';
    public ?string $entry_fees = null;
    public ?string $entry_order_id = null;
    public ?string $notes = null;
    /** @var list<array{quantity: string, price: string, at: string, fees: ?string, kind: string, order_id: ?string}> */
    public array $exits = [];

    public function mount(): void
    {
        $q = request()->query();
        $this->symbol = strtoupper((string) ($q['symbol'] ?? ''));
        $this->market = in_array($q['market'] ?? '', array_column(Market::cases(), 'value'), true) ? $q['market'] : 'crypto';
        $this->currency = in_array($q['currency'] ?? '', self::CURRENCIES, true) ? $q['currency'] : ($this->market === 'crypto' ? 'USDT' : 'INR');
        $this->direction = in_array($q['side'] ?? '', ['long', 'short'], true) ? $q['side'] : 'long';
        $this->entry_price = is_numeric($q['price'] ?? null) ? (string) $q['price'] : '';
        $this->planned_stop = is_numeric($q['stop'] ?? null) ? (string) $q['stop'] : null;
        $this->entry_at = isset($q['at']) && is_numeric($q['at'])
            ? CarbonImmutable::createFromTimestampUTC((int) $q['at'])->setTimezone($this->timezone())->format(self::LOCAL)
            : CarbonImmutable::now($this->timezone())->format(self::LOCAL);
        $this->exits = [$this->blankExit()];
    }

    public function addExit(): void
    {
        $this->exits[] = $this->blankExit();
    }

    public function removeExit(int $i): void
    {
        unset($this->exits[$i]);
        $this->exits = array_values($this->exits);
    }

    protected function rules(): array
    {
        return [
            'strategy_version_id'   => ['required', 'integer', 'exists:strategy_versions,id'],
            'symbol'                => ['required', 'string', 'max:32'],
            'market'                => ['required', Rule::enum(Market::class)],
            'currency'              => ['required', Rule::in(self::CURRENCIES)],
            'direction'             => ['required', Rule::enum(Direction::class)],
            'execution_environment' => ['required', Rule::in([ExecutionEnvironment::Live->value, ExecutionEnvironment::Paper->value])],
            'planned_stop'          => ['nullable', 'numeric', 'gt:0'],
            'planned_target'        => ['nullable', 'numeric', 'gt:0'],
            'entry_quantity'        => ['required', 'numeric', 'gt:0'],
            'entry_price'           => ['required', 'numeric', 'gt:0'],
            'entry_at'              => ['required', 'date_format:'.self::LOCAL],
            'entry_fees'            => ['required', 'numeric', 'gte:0'],
            'entry_order_id'        => ['nullable', 'string', 'max:64'],
            'notes'                 => ['nullable', 'string', 'max:255'],
            'exits'                 => ['array'],
            'exits.*.quantity'      => ['required', 'numeric', 'gt:0'],
            'exits.*.price'         => ['required', 'numeric', 'gt:0'],
            'exits.*.at'            => ['required', 'date_format:'.self::LOCAL],
            'exits.*.fees'          => ['required', 'numeric', 'gte:0'],
            'exits.*.kind'          => ['required', Rule::in([LegKind::Exit->value, LegKind::Target->value, LegKind::Stop->value])],
            'exits.*.order_id'      => ['nullable', 'string', 'max:64'],
        ];
    }

    protected function messages(): array
    {
        return [
            'entry_fees.required' => 'Enter the actual fee CoinDCX charged for this fill (0 if none).',
            'exits.*.fees.required' => 'Enter the actual fee of this fill (0 if none).',
        ];
    }

    public function save(ExecutionService $service): void
    {
        $v = $this->validate();
        abort_unless(StrategyVersion::query()->whereKey((int) $v['strategy_version_id'])
            ->whereHas('strategy', fn ($q) => $q->where('user_id', auth()->id()))->exists(), 403);

        $now = CarbonImmutable::now('UTC');
        $entryAt = $this->utc($v['entry_at']);
        if ($entryAt->gt($now)) {
            $this->addError('entry_at', 'The entry time is in the future.');

            return;
        }
        $exits = [];
        foreach ($v['exits'] as $i => $x) {
            $at = $this->utc($x['at']);
            if ($at->gt($now)) {
                $this->addError("exits.$i.at", 'This exit time is in the future.');

                return;
            }
            $exits[] = ['quantity' => (string) $x['quantity'], 'price' => (string) $x['price'], 'executedAt' => $at,
                'fees' => (string) $x['fees'], 'kind' => LegKind::from($x['kind']), 'brokerOrderId' => $x['order_id'] ?: null];
        }

        try {
            $data = new CompletedTradeData(
                plan: new ExecutionPlanData(
                    userId: auth()->id(),
                    strategyVersionId: (int) $v['strategy_version_id'],
                    symbol: strtoupper(trim($v['symbol'])),
                    market: Market::from($v['market']),
                    direction: Direction::from($v['direction']),
                    plannedAt: $entryAt,
                    executionEnvironment: ExecutionEnvironment::from($v['execution_environment']),
                    plannedQuantity: (string) $v['entry_quantity'],
                    plannedEntry: (string) $v['entry_price'],
                    plannedStop: $v['planned_stop'] !== null && $v['planned_stop'] !== '' ? (string) $v['planned_stop'] : null,
                    plannedTarget: $v['planned_target'] !== null && $v['planned_target'] !== '' ? (string) $v['planned_target'] : null,
                    currency: $v['currency'],
                    timeBasis: StrategyExecution::TIME_BASIS_UTC,
                    planRecorded: StrategyExecution::PLAN_RECORDED_AFTER_TRADE,
                ),
                entry: new OpenExecutionData(
                    quantity: (string) $v['entry_quantity'],
                    price: (string) $v['entry_price'],
                    executedAt: $entryAt,
                    fees: (string) $v['entry_fees'],
                    brokerOrderId: $v['entry_order_id'] ?: null,
                    notes: $v['notes'] ?: null,
                ),
                exits: $exits,
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('exits', $e->getMessage());

            return;
        }

        $execution = $service->recordCompletedTrade($data);
        session()->flash('status', $execution->closed_at !== null ? 'Trade logged and closed.' : 'Trade logged; it is still open.');
        $this->redirect(route('executions.show', $execution->id));
    }

    public function render(StrategyRepository $strategies)
    {
        return view('livewire.executions.log-completed-trade-form', [
            'strategies' => $strategies->listForUser(auth()->id())->load(['versions' => fn ($q) => $q->where('is_active', true)]),
            'markets'    => Market::cases(),
            'timezone'   => $this->timezone(),
        ]);
    }

    private function blankExit(): array
    {
        return ['quantity' => '', 'price' => '', 'at' => '', 'fees' => null, 'kind' => LegKind::Exit->value, 'order_id' => null];
    }

    private function timezone(): string
    {
        return auth()->user()?->timezone ?? config('app.timezone', 'UTC');
    }

    private function utc(string $local): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat(self::LOCAL, $local, $this->timezone())->setTimezone('UTC');
    }
}
