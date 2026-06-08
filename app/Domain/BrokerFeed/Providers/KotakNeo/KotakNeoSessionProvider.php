<?php

namespace App\Domain\BrokerFeed\Providers\KotakNeo;

use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\BrokerFeed\DTOs\BrokerSessionData;
use App\Domain\BrokerFeed\Exceptions\BrokerFeedException;

/**
 * Session state for the Kotak feed. The live session lives in the sidecar (not
 * in Laravel's broker_sessions table), so `isConnected()` proxies the sidecar's
 * status. The cockpit / "Fetch from broker" gate only needs isConnected();
 * login is driven by `kotak:connect`.
 */
final class KotakNeoSessionProvider implements BrokerSessionProvider
{
    public function __construct(
        private readonly KotakNeoSidecarClient $client,
    ) {}

    public function isConnected(int $userId): bool
    {
        try {
            return (bool) ($this->client->status()['connected'] ?? false);
        } catch (\Throwable) {
            // Sidecar down / unreachable → simply "not connected" for the UI.
            return false;
        }
    }

    public function currentSession(int $userId): ?BrokerSessionData
    {
        // Kotak sessions are not mirrored into Laravel; the sidecar owns them.
        return null;
    }

    public function ensureFresh(int $userId): BrokerSessionData
    {
        throw new BrokerFeedException('Kotak sessions are managed by the sidecar — run `php artisan kotak:connect`.');
    }
}
