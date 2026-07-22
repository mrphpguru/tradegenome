<?php

namespace App\Livewire\Market\Detail;

use App\Domain\MarketData\Header\Query\MarketHeaderReadModel;
use Livewire\Component;

/**
 * Section 1 · Header — identifies the market: symbol, price, change, exchange, freshness, session
 * status. Live: the blade polls (wire:poll) so the price and freshness re-derive on an interval
 * from the latest capture. Read-only; nothing stored. Fields fixed by docs/market/MARKET_PAGE_SPEC.md.
 */
class MarketHeader extends Component
{
    public string $symbol = '';

    public function render(MarketHeaderReadModel $header)
    {
        return view('livewire.market.detail.market-header', [
            'h' => $header->for($this->symbol),
        ]);
    }
}
