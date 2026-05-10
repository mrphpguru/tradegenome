<?php

namespace App\Livewire\Trades;

use App\Domain\Trades\DTOs\TradeData;
use App\Domain\Trades\Enums\Market;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Services\TradeService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Component;

class TradeForm extends Component
{
    public string $symbol = '';
    public string $market = '';
    public string $side = TradeSide::Buy->value;
    public string $quantity = '';
    public string $entry_price = '';
    public ?string $stop_loss = null;
    public ?string $take_profit = null;
    public ?string $notes = null;

    protected function rules(): array
    {
        return [
            'symbol'      => ['required', 'string', 'max:32'],
            'market'      => ['required', Rule::enum(Market::class)],
            'side'        => ['required', Rule::enum(TradeSide::class)],
            'quantity'    => ['required', 'numeric', 'gt:0'],
            'entry_price' => ['required', 'numeric', 'gt:0'],
            'stop_loss'   => ['nullable', 'numeric', 'gt:0'],
            'take_profit' => ['nullable', 'numeric', 'gt:0'],
            'notes'       => ['nullable', 'string', 'max:2000'],
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'entry_price' => 'entry price',
            'stop_loss'   => 'stop loss',
            'take_profit' => 'take profit',
        ];
    }

    public function save(TradeService $trades): void
    {
        $validated = $this->validate();

        $trades->record(new TradeData(
            userId:     auth()->id(),
            symbol:     strtoupper(trim($validated['symbol'])),
            market:     Market::from($validated['market']),
            side:       TradeSide::from($validated['side']),
            quantity:   (string) $validated['quantity'],
            entryPrice: (string) $validated['entry_price'],
            status:     TradeStatus::Open,
            openedAt:   CarbonImmutable::now(),
            stopLoss:   $this->nullableDecimal($validated['stop_loss'] ?? null),
            takeProfit: $this->nullableDecimal($validated['take_profit'] ?? null),
            notes:      $validated['notes'] ?? null,
        ));

        session()->flash('status', 'Trade recorded successfully.');

        $this->redirect(route('trades.index'));
    }

    private function nullableDecimal(mixed $value): ?string
    {
        return ($value === null || $value === '') ? null : (string) $value;
    }

    public function render()
    {
        return view('livewire.trades.trade-form', [
            'markets' => Market::cases(),
            'sides'   => TradeSide::cases(),
        ]);
    }
}
