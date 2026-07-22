<?php

namespace App\Livewire\Market\Detail;

use Livewire\Component;

/**
 * Section 9 · Timeline — replay of the session's important market events.
 *
 * V1 skeleton — renders placeholders only. No data, no queries, no derivation.
 * Fields are fixed by docs/market/MARKET_PAGE_SPEC.md; an engine populates them later.
 */
class MarketTimeline extends Component
{
    public string $symbol = '';

    public function render()
    {
        return view('livewire.market.detail.market-timeline');
    }
}
