<?php

namespace App\Livewire\Market;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoConnector;
use App\Domain\MarketData\Services\FeedHealth;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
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

    /**
     * The Fyers browser-login URL — the manual FALLBACK path. The primary path is now unattended
     * TOTP login (fyers:connect / the sidecar's /session/login), so this is only needed if TOTP is
     * unavailable: it opens the OAuth page, the callback stores the code, and Activate mints the
     * token. Surfaced in the UI so the fallback is one click rather than a terminal step.
     */
    public function getFyersAuthUrlProperty(): string
    {
        return 'https://api-t1.fyers.in/api/v3/generate-authcode?'.http_build_query([
            'client_id' => config('fyers.client_id'),
            'redirect_uri' => config('fyers.redirect_uri'),
            'response_type' => 'code',
            'state' => 'tg',
        ]);
    }

    /** Live Fyers session status from the isolated sidecar (never throws — degrades to unknown). */
    public function getFyersStatusProperty(): array
    {
        try {
            $r = Http::withHeaders(['X-Sidecar-Key' => config('fyers.sidecar_secret')])
                ->timeout(8)
                ->get(rtrim((string) config('fyers.sidecar_url'), '/').'/session/status');

            return $r->successful() ? $r->json() : ['connected' => false, 'has_token' => false, 'reachable' => false];
        } catch (\Throwable) {
            return ['connected' => false, 'has_token' => false, 'reachable' => false];
        }
    }

    /**
     * Mint the Fyers token from the auth code the callback stored — the click after completing the
     * browser login. Idempotent; safe to press if already connected (it just re-reports status).
     */
    public function activateFyers(): void
    {
        try {
            $r = Http::withHeaders(['X-Sidecar-Key' => config('fyers.sidecar_secret')])
                ->timeout(25)
                ->post(rtrim((string) config('fyers.sidecar_url'), '/').'/session/activate');

            if ($r->successful() && ($r->json('has_token') ?? false)) {
                $this->flashMessage('Fyers session activated — token live for ~24h.', true);
            } else {
                $this->flashMessage('Fyers activation failed: '.($r->json('detail') ?? 'complete the browser login first'), false);
            }
        } catch (\Throwable $e) {
            $this->flashMessage('Fyers sidecar unreachable: '.$e->getMessage(), false);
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
