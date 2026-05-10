<?php

namespace App\Livewire\Trades;

use App\Domain\Trades\DTOs\ClosePositionData;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use App\Domain\Trades\Repositories\Contracts\TradeRepository;
use App\Domain\Trades\Services\TradeService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

class CloseTradeForm extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $tradeId;

    public string $exit_price = '';
    public string $closed_at = '';

    public function mount(Trade $trade): void
    {
        $this->tradeId   = $trade->id;
        $this->closed_at = now()->format('Y-m-d\TH:i');
    }

    protected function rules(): array
    {
        return [
            'exit_price' => ['required', 'numeric', 'gt:0'],
            'closed_at'  => ['required', 'date', 'before_or_equal:now'],
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'exit_price' => 'exit price',
            'closed_at'  => 'close time',
        ];
    }

    public function close(TradeService $trades, TradeRepository $repo): void
    {
        $validated = $this->validate();

        $trade = $repo->findByIdForUser($this->tradeId, auth()->id());
        abort_if($trade === null, 404);
        $this->authorize('update', $trade);
        abort_if($trade->status !== TradeStatus::Open, 422, 'Trade is not open.');

        $trades->close($trade, new ClosePositionData(
            exitPrice: (string) $validated['exit_price'],
            closedAt:  CarbonImmutable::parse($validated['closed_at']),
        ));

        session()->flash('status', 'Position closed.');
        $this->redirect(route('trades.show', $this->tradeId));
    }

    public function cancelTrade(TradeService $trades, TradeRepository $repo): void
    {
        $trade = $repo->findByIdForUser($this->tradeId, auth()->id());
        abort_if($trade === null, 404);
        $this->authorize('update', $trade);
        abort_if($trade->status !== TradeStatus::Open, 422, 'Trade is not open.');

        $trades->cancel($trade);

        session()->flash('status', 'Trade cancelled.');
        $this->redirect(route('trades.show', $this->tradeId));
    }

    public function render()
    {
        return view('livewire.trades.close-trade-form');
    }
}
