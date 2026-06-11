<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\MarketSession;
use Illuminate\Console\Command;

/**
 * MD-2 health check — the last forward (Kotak) capture per underlying, its freshness,
 * and whether each market is open now. Exits non-zero when the broker session is down
 * or an open market hasn't been captured within the cadence, so it can drive alerts
 * (e.g. `php artisan market:capture-status || notify ...`).
 */
class CaptureStatusCommand extends Command
{
    protected $signature = 'market:capture-status';

    protected $description = 'Health check: last option-chain capture + freshness per underlying (MD-2).';

    /** Captures run every 5 min; flag an open market with nothing fresher than this. */
    private const STALE_MINUTES = 12;

    public function handle(MarketSession $session, BrokerSessionProvider $sessions): int
    {
        $connected = false;
        try {
            $connected = $sessions->isConnected(0);
        } catch (\Throwable) {
            // treated as disconnected below
        }

        $this->line('Broker session: '.($connected ? '<info>connected</info>' : '<error>disconnected</error>'));

        $problems = ! $connected;
        $rows = [];

        foreach (config('marketdata.capture.underlyings', []) as $spec) {
            $last = OptionChainCapture::query()
                ->where('underlying', $spec['name'])->where('source', 'kotak')
                ->withCount('strikes')->latest('captured_at')->first();

            $open = $session->isOpen($spec['session']);
            $age = $last ? (int) abs(round($last->captured_at->diffInMinutes(now()))) : null;
            $stale = $open && ($last === null || $age > self::STALE_MINUTES);
            $problems = $problems || $stale;

            $rows[] = [
                $spec['name'],
                $open ? 'open' : 'closed',
                $last ? $last->captured_at->timezone('Asia/Kolkata')->format('d M H:i') : '—',
                $last ? "{$age}m ago" : 'never',
                $last->status ?? '—',
                $last?->strikes_count ?? 0,
                $stale ? '⚠ STALE' : ($open ? '● live' : '· idle'),
            ];
        }

        $this->table(
            ['Underlying', 'Market', 'Last capture (IST)', 'Age', 'Status', 'Strikes', 'Health'],
            $rows,
        );

        if ($problems) {
            $this->warn('Issues detected — broker session down or an open market is stale.');

            return self::FAILURE;
        }

        $this->info('All tracked markets are fresh (or idle outside hours).');

        return self::SUCCESS;
    }
}
