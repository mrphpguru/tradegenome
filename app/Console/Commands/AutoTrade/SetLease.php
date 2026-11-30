<?php

namespace App\Console\Commands\AutoTrade;

use App\Domain\AutoTrade\Services\AutoTradeLease;
use Illuminate\Console\Command;

/**
 * Names the one machine that may send auto trade orders (99_AUTO_TRADE_EXECUTION.md §4). Run ON the machine:
 * `php artisan auto-trade:lease t40`. Without a host it shows who holds it. Never offered on the panel or Telegram.
 */
class SetLease extends Command
{
    protected $signature = 'auto-trade:lease {host? : the machine\'s host name (as the Sentinel auto job reports it)}';

    protected $description = 'Show or move the auto trade single-runner lease';

    public function handle(AutoTradeLease $lease): int
    {
        $host = $this->argument('host');
        if ($host === null) {
            $s = $lease->show();
            $this->line($s['holder'] ? "Held by {$s['holder']} since {$s['since']} (last heartbeat {$s['heartbeat_at']})." : 'No machine holds the lease: nothing can be sent.');

            return self::SUCCESS;
        }
        if (! preg_match('/^[A-Za-z0-9._-]{1,64}$/', (string) $host)) {
            $this->error('A host name: letters, digits, dot, dash, underscore.');

            return self::FAILURE;
        }
        $old = $lease->set((string) $host);
        $this->info("Lease now held by {$host}".($old ? " (was {$old})." : ' (nobody held it).'));

        return self::SUCCESS;
    }
}
