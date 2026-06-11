<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Services\CaptureHealth;
use Illuminate\Console\Command;

/**
 * MD-2 health check — the last forward (Kotak) capture per underlying, its freshness,
 * and whether each market is open now. Exits non-zero when the broker session is down
 * or an open market hasn't been captured within the cadence, so it can drive alerts
 * (e.g. `php artisan market:capture-status || notify ...`). Same data as the admin
 * Capture Health page (both read CaptureHealth).
 */
class CaptureStatusCommand extends Command
{
    protected $signature = 'market:capture-status';

    protected $description = 'Health check: last option-chain capture + freshness per underlying (MD-2).';

    public function handle(CaptureHealth $health): int
    {
        $snap = $health->snapshot();

        $this->line('Broker session: '.($snap['connected'] ? '<info>connected</info>' : '<error>disconnected</error>'));

        $this->table(
            ['Underlying', 'Market', 'Last capture (IST)', 'Age', 'Status', 'Strikes', 'Health'],
            array_map(fn ($r) => [
                $r['name'],
                $r['open'] ? 'open' : 'closed',
                $r['lastAt']?->format('d M H:i') ?? '—',
                $r['age'] !== null ? "{$r['age']}m ago" : 'never',
                $r['status'] ?? '—',
                $r['strikes'],
                $r['stale'] ? '⚠ STALE' : ($r['open'] ? '● live' : '· idle'),
            ], $snap['rows']),
        );

        if (! $snap['healthy']) {
            $this->warn('Issues detected — broker session down or an open market is stale.');

            return self::FAILURE;
        }

        $this->info('All tracked markets are fresh (or idle outside hours).');

        return self::SUCCESS;
    }
}
