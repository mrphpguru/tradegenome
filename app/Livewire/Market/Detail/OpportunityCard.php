<?php

namespace App\Livewire\Market\Detail;

use App\Domain\MarketData\Opportunity\Query\OpportunityCardReadModel;
use Livewire\Component;

/**
 * Section 7 · Opportunity — the current setup, its stage and what is still missing.
 *
 * ACTIVATED 2026-07-21 (Sprint 6). Projects the existing OpportunityEngine (OE-1) through
 * OpportunityCardReadModel. It answers "is there a trade worth preparing for?" and never
 * "should I buy?" — there is no buy/sell field, and setup names are restricted to the five
 * canonical opportunities.
 */
class OpportunityCard extends Component
{
    public string $symbol = '';

    public function render(OpportunityCardReadModel $opportunity)
    {
        return view('livewire.market.detail.opportunity-card', [
            'op' => $opportunity->for($this->symbol, (int) auth()->id()),
        ]);
    }
}
