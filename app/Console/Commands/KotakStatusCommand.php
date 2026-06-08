<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * Show the Kotak Neo sidecar session state (and a quick position count) without
 * re-authenticating.
 */
class KotakStatusCommand extends Command
{
    protected $signature = 'kotak:status {--positions : Also fetch and count today\'s positions}';

    protected $description = 'Show the Kotak Neo sidecar session status.';

    public function handle(KotakNeoSidecarClient $client): int
    {
        try {
            $status = $client->status();
        } catch (Throwable $e) {
            $this->error('Sidecar unreachable: '.$e->getMessage());

            return self::FAILURE;
        }

        $connected = (bool) ($status['connected'] ?? false);
        $this->line('Connected: '.($connected ? 'yes' : 'no').($status['since'] ? ' (since '.$status['since'].')' : ''));

        if ($connected && $this->option('positions')) {
            try {
                $this->line('Closed positions today: '.count($client->positions()));
            } catch (Throwable $e) {
                $this->warn('Positions fetch failed: '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
