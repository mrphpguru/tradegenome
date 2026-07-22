<?php

namespace App\Livewire\Market\Detail;

use Livewire\Component;

/**
 * Section 12 · Developer Facts — internal validation surface. Collapsed by default.
 *
 * V1 skeleton — renders placeholders only. No data, no queries, no derivation.
 * Fields are fixed by docs/market/MARKET_PAGE_SPEC.md; an engine populates them later.
 */
class DeveloperFactsPanel extends Component
{
    public string $symbol = '';

    public function render()
    {
        return view('livewire.market.detail.developer-facts-panel');
    }
}
