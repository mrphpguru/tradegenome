<?php

namespace App\Livewire\Market\Detail;

use App\Domain\MarketData\Summary\Query\MarketSummaryReadModel;
use Livewire\Component;

/**
 * Section 2 · Market Summary — the 10-second overview of current conditions.
 *
 * ACTIVATED 2026-07-21 (Sprint 5). A summary of summaries: it reuses the Evidence read model and
 * the existing Market State Engine, and performs no market analysis of its own. Market State and
 * Volatility come from an engine that only reads live data, so they are honestly blank outside
 * market hours.
 */
class MarketSummaryCard extends Component
{
    public string $symbol = '';

    public function render(MarketSummaryReadModel $summary)
    {
        return view('livewire.market.detail.market-summary-card', [
            'ms' => $summary->for($this->symbol),
        ]);
    }
}
