<?php

namespace App\Livewire\Market\Detail;

use Livewire\Component;

/**
 * Section 10 · My Performance — connects market intelligence to the trader's own record.
 *
 * V1 skeleton — renders placeholders only. No data, no queries, no derivation.
 * Fields are fixed by docs/market/MARKET_PAGE_SPEC.md; an engine populates them later.
 */
class MarketPerformanceCard extends Component
{
    public string $symbol = '';

    public function render()
    {
        return view('livewire.market.detail.market-performance-card');
    }
}
