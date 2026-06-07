<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * Daily Kotak Neo login through the sidecar. With KOTAK_TOTP_SECRET set in
 * sidecar/.env the login is hands-off; otherwise pass --totp=<code>.
 */
class KotakConnectCommand extends Command
{
    protected $signature = 'kotak:connect {--totp= : Authenticator TOTP code (omit if KOTAK_TOTP_SECRET is set)}';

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

        $this->info('Kotak Neo connected'.($status['since'] ? ' (since '.$status['since'].')' : '').'.');

        return self::SUCCESS;
    }
}
