<?php

namespace App\Domain\BrokerFeed\Providers\KotakNeo;

use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Models\BrokerSession;
use App\Models\User;

/**
 * Establishes the daily Kotak Neo session through the sidecar and records the
 * connected marker — shared by the `kotak:connect` command, the scheduled morning
 * login, and the Capture Health page's "Reconnect" button so there is one path
 * (and one explanation of the marker row) instead of three copies.
 *
 * Hands-off when KOTAK_TOTP_SECRET is set in sidecar/.env; otherwise pass $totp.
 */
final class KotakNeoConnector
{
    public function __construct(private readonly KotakNeoSidecarClient $client) {}

    /**
     * Log in via the sidecar and mark the owner connected. Throws on failure (sidecar
     * down, bad/absent TOTP) — callers surface the message.
     *
     * @return array<string, mixed> the sidecar status payload
     */
    public function connect(?string $totp = null, ?int $userId = null): array
    {
        $status = $this->client->login($totp);
        $this->markConnected($userId);

        return $status;
    }

    /**
     * The live Kotak session lives in the sidecar's memory, not in broker_sessions.
     * But the scheduled `broker:sync-executions --all` sweep discovers "connected"
     * users via that table — so on a successful login we upsert a tokenless marker
     * row (provider=kotak_neo, active) for the owner. Without it the sweep would
     * silently find no one and never stage Kotak fills.
     */
    private function markConnected(?int $userId): void
    {
        $owner = $userId !== null
            ? User::find($userId)
            : User::query()->orderBy('id')->first();

        if ($owner === null) {
            return;
        }

        BrokerSession::updateOrCreate(
            ['user_id' => $owner->id, 'provider' => BrokerProvider::KotakNeo->value],
            [
                'status' => BrokerSessionStatus::Active->value,
                'issued_at' => now(),
                'expires_at' => null,
                'last_error' => null,
            ],
        );
    }
}
