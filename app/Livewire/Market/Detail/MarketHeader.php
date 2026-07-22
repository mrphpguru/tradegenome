<?php

namespace App\Livewire\Market\Detail;

use Livewire\Component;

/**
 * Section 1 · Header — identifies the market: symbol, price, change, exchange, freshness, session status.
 *
 * V1 skeleton — renders placeholders only. No data, no queries, no derivation.
 * Fields are fixed by docs/market/MARKET_PAGE_SPEC.md; an engine populates them later.
 */
class MarketHeader extends Component
{
    public string $symbol = '';

    public function render()
    {
        return view('livewire.market.detail.market-header');
    }
}
