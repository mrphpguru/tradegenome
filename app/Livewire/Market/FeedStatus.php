<?php

namespace App\Livewire\Market;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoConnector;
use App\Domain\MarketData\Services\FeedHealth;
use Illuminate\Support\Facades\Artisan;
use Livewire\Component;

/**
 * Feed Status panel — broker/provider connectivity for both feeds, with the reconnect
 * actions centralized here (the Option Chain Monitor keeps its own for convenience).
 */
class FeedStatus extends Component
{
    public ?string $flash = null;
    public bool $flashOk = false;

    /** Re-establish the Kotak session via the sidecar (hands-off if KOTAK_TOTP_SECRET is set). */
    public function reconnectKotak(KotakNeoConnector $connector): void
    {
        try {
            $connector->connect(userId: (int) auth()->id());
            $this->flashMessage('Kotak reconnected — capture resumes on the next cycle.', true);
        } catch (\Throwable $e) {
            $this->flashMessage('Kotak reconnect failed: '.$e->getMessage(), false);
        }
    }

    /** Re-authenticate the SmartAPI execution-feed session (broker:connect). */
    public function reconnectSmartApi(): void
    {
        try {
            $code = Artisan::call('broker:connect', ['--user' => (int) auth()->id()]);
            $this->flashMessage($code === 0 ? 'SmartAPI session refreshed.' : 'SmartAPI reconnect returned a non-zero status — check the logs.', $code === 0);
        } catch (\Throwable $e) {
            $this->flashMessage('SmartAPI reconnect failed: '.$e->getMessage(), false);
        }
    }

    private function flashMessage(string $message, bool $ok): void
    {
        $this->flash = $message;
        $this->flashOk = $ok;
    }

    public function render(FeedHealth $health)
    {
        return view('livewire.market.feed-status', $health->snapshot());
    }
}
