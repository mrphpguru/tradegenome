<?php

namespace App\Livewire\Market\Detail;

use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Market Detail page — the permanent UI contract defined by docs/market/MARKET_PAGE_SPEC.md.
 *
 * V1 IS A SKELETON BY DESIGN. It holds no data, queries nothing and derives nothing; every field
 * renders the spec's placeholder until an engine populates it. That is the point: the layout is
 * frozen now so engines can fill existing fields later without the page being redesigned around
 * whichever engine happened to ship next.
 *
 * Layout choice (the spec lists sections linearly but requires a sticky sidebar): the sidebar
 * carries the three "should I care at all" sections — Summary, Opportunity, My Performance — so
 * they stay in view while the trader scrolls the evidence in the main column. Decision-first, per
 * principle 1.
 *
 * Symbol is a route parameter only. It is uppercased for display and passed to children; it is NOT
 * resolved against instruments, because resolving it would be backend work.
 */
#[Layout('components.app-layout')]
class MarketDetailPage extends Component
{
    public string $symbol = '';

    public function mount(string $symbol = 'NIFTY'): void
    {
        $this->symbol = strtoupper(trim($symbol)) ?: 'NIFTY';
    }

    public function render()
    {
        return view('livewire.market.detail.market-detail-page');
    }
}
