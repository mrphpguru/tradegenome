<?php

namespace App\Livewire\Market;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoConnector;
use App\Domain\MarketData\Services\CaptureHealth;
use Illuminate\Support\Facades\Artisan;
use Livewire\Component;

/**
 * Admin monitor for the forward option-chain capture (MD-2). Polls the shared
 * CaptureHealth snapshot so the owner can confirm at a glance that the archive is
 * filling through the trading day, and spot a dropped session or stale market.
 *
 * The Kotak session lives in the sidecar's memory and lapses daily — the two
 * actions here let the owner restore it and force an immediate capture from the
 * page, instead of SSHing in to run the CLI every morning.
 */
class CaptureStatus extends Component
{
    public ?string $flash = null;
    public bool $flashOk = false;

    /** Re-establish the Kotak session via the sidecar (hands-off if KOTAK_TOTP_SECRET is set). */
    public function reconnect(KotakNeoConnector $connector): void
    {
        try {
            $connector->connect(userId: (int) auth()->id());
            $this->flashMessage('Broker reconnected — captures will resume on the next cycle.', true);
        } catch (\Throwable $e) {
            $this->flashMessage('Reconnect failed: '.$e->getMessage(), false);
        }
    }

    /** Run one capture immediately so a stale market fills now instead of waiting for the 5-min cycle. */
    public function captureNow(): void
    {
        try {
            Artisan::call('market:capture-chains');
            $this->flashMessage('Capture run triggered.', true);
        } catch (\Throwable $e) {
            $this->flashMessage('Capture failed: '.$e->getMessage(), false);
        }
    }

    private function flashMessage(string $message, bool $ok): void
    {
        $this->flash = $message;
        $this->flashOk = $ok;
    }

    public function render(CaptureHealth $health)
    {
        return view('livewire.market.capture-status', $health->snapshot());
    }
}
