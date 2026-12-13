<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\CandleHealth;
use Livewire\Component;

/**
 * Admin monitor for 1-minute bar freshness in the canonical store (instrument_bars, via CandleHealth).
 * The candle counterpart to CaptureStatus: it shows the per-instrument freshness +
 * today's coverage from the shared CandleHealth snapshot, and lets the owner force a
 * sync from the page instead of SSHing in to run the CLI.
 */
class CandleMonitor extends Component
{
    public ?string $flash = null;

    public bool $flashOk = false;

    private function flashMessage(string $message, bool $ok): void
    {
        $this->flash = $message;
        $this->flashOk = $ok;
    }

    public function render(CandleHealth $health)
    {
        return view('livewire.market.candle-monitor', $health->snapshot());
    }
}
