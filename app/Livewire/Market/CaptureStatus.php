<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\CaptureHealth;
use Livewire\Component;

/**
 * Admin monitor for the forward option-chain capture (MD-2). Polls the shared
 * CaptureHealth snapshot so the owner can confirm at a glance that the archive is
 * filling through the trading day, and spot a dropped session or stale market.
 */
class CaptureStatus extends Component
{
    public function render(CaptureHealth $health)
    {
        return view('livewire.market.capture-status', $health->snapshot());
    }
}
