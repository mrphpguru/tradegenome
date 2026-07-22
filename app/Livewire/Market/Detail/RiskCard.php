<?php

namespace App\Livewire\Market\Detail;

use Livewire\Component;

/**
 * Section 8 · Risk — placeholder in v1 per the spec; collapsed by default.
 *
 * V1 skeleton — renders placeholders only. No data, no queries, no derivation.
 * Fields are fixed by docs/market/MARKET_PAGE_SPEC.md; an engine populates them later.
 */
class RiskCard extends Component
{
    public string $symbol = '';

    public function render()
    {
        return view('livewire.market.detail.risk-card');
    }
}
