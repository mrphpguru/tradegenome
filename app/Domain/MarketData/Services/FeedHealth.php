<?php

namespace App\Domain\MarketData\Services;

use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Models\BrokerSession;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use Carbon\CarbonImmutable;

/**
 * Feed / broker connectivity for the Operations Center. Kotak Neo (the primary
 * option-chain capture feed) lives in the sidecar's memory — probed live over HTTP;
 * SmartAPI (the execution-feed session) is read from broker_sessions. Read-only —
 * reconnect actions live on the Livewire page.
 *
 * Note: candles:sync-live authenticates to SmartAPI independently per run with the
 * historical key, so an absent persisted SmartAPI session is informational, not a
 * capture outage (the Candle Monitor is the source of truth for candle health).
 */
final class FeedHealth
{
    public function __construct(private readonly KotakNeoSidecarClient $kotak) {}

    /**
     * @return array{healthy: bool, asOf: CarbonImmutable, providers: array<int, array<string, mixed>>}
     */
    public function snapshot(): array
    {
        $providers = [$this->kotakProvider(), $this->smartApiProvider()];

        return [
            'healthy' => collect($providers)->doesntContain(fn ($p) => $p['status'] === 'down'),
            'asOf' => CarbonImmutable::now('Asia/Kolkata'),
            'providers' => $providers,
        ];
    }

    private function kotakProvider(): array
    {
        $connected = false;
        $since = null;
        $detail = 'Sidecar unreachable — start it on the host';

        try {
            $status = $this->kotak->status();
            $connected = (bool) ($status['connected'] ?? false);
            $since = $status['since'] ?? null;
            $detail = $connected ? 'Sidecar session live' : 'Sidecar reachable, not logged in';
        } catch (\Throwable) {
            // treated as unreachable
        }

        return [
            'key' => 'kotakneo',
            'label' => 'Kotak Neo (sidecar)',
            'role' => 'Live option-chain capture · primary',
            'connected' => $connected,
            'since' => $since,
            'detail' => $detail,
            'status' => $connected ? 'ok' : 'down',
            'action' => 'reconnectKotak',
            'actionLabel' => 'Reconnect Kotak',
        ];
    }

    private function smartApiProvider(): array
    {
        $session = BrokerSession::query()
            ->where('provider', BrokerProvider::SmartApi->value)
            ->latest('issued_at')
            ->first();

        $fresh = $session?->isFresh() ?? false;
        $connected = $session !== null && $session->status === BrokerSessionStatus::Active;

        $detail = match (true) {
            $session === null => 'No persisted session · candle sync self-authenticates per run',
            $fresh => 'Session issued today',
            default => 'Session stale · re-auths on next call',
        };

        return [
            'key' => 'smartapi',
            'label' => 'Angel One SmartAPI',
            'role' => 'Historical candles · execution feed',
            'connected' => $connected,
            'since' => $session?->issued_at?->timezone('Asia/Kolkata')?->format('d M H:i'),
            'detail' => $detail,
            'status' => $fresh ? 'ok' : 'info',
            'action' => 'reconnectSmartApi',
            'actionLabel' => 'Reconnect SmartAPI',
        ];
    }
}
