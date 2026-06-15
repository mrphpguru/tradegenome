<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoConnector;
use Illuminate\Console\Command;
use Throwable;

/**
 * Daily Kotak Neo login through the sidecar. With KOTAK_TOTP_SECRET set in
 * sidecar/.env the login is hands-off; otherwise pass --totp=<code>. The login +
 * session-marker logic lives in KotakNeoConnector (shared with the scheduled
 * morning login and the Capture Health "Reconnect" button).
 */
class KotakConnectCommand extends Command
{
    protected $signature = 'kotak:connect
        {--totp= : Authenticator TOTP code (omit if KOTAK_TOTP_SECRET is set)}
        {--user= : Owner user id for the session marker (defaults to the first user)}';

    protected $description = 'Establish the Kotak Neo session via the sidecar (daily login).';

    public function handle(KotakNeoConnector $connector): int
    {
        $totp = $this->option('totp');
        $user = $this->option('user');

        try {
            $status = $connector->connect(
                $totp !== null ? (string) $totp : null,
                $user !== null ? (int) $user : null,
            );
        } catch (Throwable $e) {
            $this->error('Kotak connect failed: '.$e->getMessage());
            $this->line('Is the sidecar running? (cd sidecar; uvicorn main:app --port 8765)');

            return self::FAILURE;
        }

        $this->info('Kotak Neo connected'.(($status['since'] ?? null) ? ' (since '.$status['since'].')' : '').'.');

        return self::SUCCESS;
    }
}
