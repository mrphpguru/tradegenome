<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Models\BrokerSession;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Models\User;
use Illuminate\Console\Command;
use Throwable;

/**
 * Daily Kotak Neo login through the sidecar. With KOTAK_TOTP_SECRET set in
 * sidecar/.env the login is hands-off; otherwise pass --totp=<code>.
 */
class KotakConnectCommand extends Command
{
    protected $signature = 'kotak:connect
        {--totp= : Authenticator TOTP code (omit if KOTAK_TOTP_SECRET is set)}
        {--user= : Owner user id for the session marker (defaults to the first user)}';

    protected $description = 'Establish the Kotak Neo session via the sidecar (daily login).';

    public function handle(KotakNeoSidecarClient $client): int
    {
        $totp = $this->option('totp');

        try {
            $status = $client->login($totp !== null ? (string) $totp : null);
        } catch (Throwable $e) {
            $this->error('Kotak connect failed: '.$e->getMessage());
            $this->line('Is the sidecar running? (cd sidecar; uvicorn main:app --port 8765)');

            return self::FAILURE;
        }

        $this->markConnected();

        $this->info('Kotak Neo connected'.($status['since'] ? ' (since '.$status['since'].')' : '').'.');

        return self::SUCCESS;
    }

    /**
     * The live Kotak session lives in the sidecar's memory, not in broker_sessions.
     * But the scheduled `broker:sync-executions --all` sweep discovers "connected"
     * users via that table — so on a successful login we upsert a tokenless marker
     * row (provider=kotak_neo, active) for the owner. Without it the sweep would
     * silently find no one and never stage Kotak fills.
     */
    private function markConnected(): void
    {
        $owner = $this->resolveOwner();

        if ($owner === null) {
            $this->warn('No user to attach the session marker to — `--all` sweep will not see this session.');

            return;
        }

        BrokerSession::updateOrCreate(
            ['user_id' => $owner->id, 'provider' => BrokerProvider::KotakNeo->value],
            [
                'status'     => BrokerSessionStatus::Active->value,
                'issued_at'  => now(),
                'expires_at' => null,
                'last_error' => null,
            ],
        );
    }

    private function resolveOwner(): ?User
    {
        $id = $this->option('user');

        return $id !== null
            ? User::find((int) $id)
            : User::query()->orderBy('id')->first();
    }
}
