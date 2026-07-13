<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\CandleHealth;
use Illuminate\Support\Facades\Artisan;
use Livewire\Component;

/**
 * Admin monitor for the near-live candle sync (candles:sync-live → market_candles).
 * The candle counterpart to CaptureStatus: it shows the per-instrument freshness +
 * today's coverage from the shared CandleHealth snapshot, and lets the owner force a
 * sync from the page instead of SSHing in to run the CLI.
 */
class CandleMonitor extends Component
{
    public ?string $flash = null;
    public bool $flashOk = false;

    /** Force one candle sync now so a stale instrument fills immediately instead of waiting for the next minute. */
    public function syncNow(): void
    {
        try {
            Artisan::call('candles:sync-live');
            $this->flashMessage('Candle sync triggered — the table will refresh on the next poll.', true);
        } catch (\Throwable $e) {
            $this->flashMessage('Sync failed: '.$e->getMessage(), false);
        }
    }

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
