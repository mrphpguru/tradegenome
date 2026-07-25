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

    /**
     * The page's ONE timeframe (PD-1, 2026-07-25) — the "Analysis Timeframe" selector in the PAGE
     * HEADER owns it (moved out of the chart on product review so the trader never scrolls to change
     * it). Every candle/structure card reads it reactively; the chart consumes it via the event below.
     */
    public string $timeframe = '15m';

    /** The one set of analysis timeframes, high → low (the page's single selector). */
    public const TIMEFRAMES = ['1d' => '1D', '4h' => '4H', '1h' => '1H', '15m' => '15M', '5m' => '5M', '1m' => '1M'];

    public function mount(string $symbol = 'NIFTY'): void
    {
        $this->symbol = strtoupper(trim($symbol)) ?: 'NIFTY';
    }

    /**
     * The page header's selector — the single source of truth for the page timeframe. Reactive cards
     * pick up `$this->timeframe`; the chart (a consumer, no longer the owner) reloads its canvas off
     * the dispatched event.
     */
    public function setTimeframe(string $timeframe): void
    {
        if (! array_key_exists($timeframe, self::TIMEFRAMES)) {
            return;
        }

        $this->timeframe = $timeframe;
        $this->dispatch('page-timeframe-changed', timeframe: $timeframe);
    }

    public function render()
    {
        return view('livewire.market.detail.market-detail-page');
    }
}
