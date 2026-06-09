<?php

namespace App\Livewire\Market;

use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\MarketData\Services\MarketCockpitAssembler;
use Livewire\Component;

/**
 * Market Cockpit — one screen for the instruments the trader watches before
 * deciding: live price (front-month future proxy), advance/decline breadth, and
 * per-strike PCR bands. Polls on a slower cadence than the watchlist (the PCR +
 * breadth batch-quotes are heavier). Derive-on-read; nothing is stored.
 */
class MarketCockpit extends Component
{
    public ?string $error = null;

    public function render(MarketCockpitAssembler $assembler, BrokerSessionProvider $sessions)
    {
        $connected = false;
        $rows = collect();

        try {
            $connected = $sessions->isConnected(auth()->id());
            if ($connected) {
                $rows = $assembler->assemble();
            }
            $this->error = null;
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }

        return view('livewire.market.market-cockpit', compact('rows', 'connected'));
    }
}
