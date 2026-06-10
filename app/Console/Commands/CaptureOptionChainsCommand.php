<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\MarketData\Services\OptionChainCaptureService;
use Illuminate\Console\Command;

/**
 * MD-2 forward capture. Snapshots the full nearest-expiry option chain for each
 * configured underlying whose market is open, via the live Kotak feed. Scheduled
 * every 5 min; needs a live broker session. --force ignores the market-hours gate.
 */
class CaptureOptionChainsCommand extends Command
{
    protected $signature = 'market:capture-chains {--force : Ignore the market-hours gate}';

    protected $description = 'Capture full option-chain OI snapshots for the tracked underlyings (MD-2).';

    public function handle(OptionChainCaptureService $service, BrokerSessionProvider $sessions): int
    {
        if (! config('marketdata.capture.enabled') && ! $this->option('force')) {
            $this->warn('Capture disabled (MARKETDATA_CAPTURE_ENABLED=false). Use --force to run anyway.');

            return self::SUCCESS;
        }

        // Capture is global reference data; any connected session can read quotes.
        if (! $sessions->isConnected(auth()->id() ?? 0)) {
            $this->error('No live broker session — skipping capture.');

            return self::FAILURE;
        }

        $results = $service->captureAll((bool) $this->option('force'));

        if ($results === []) {
            $this->info('No markets open — nothing captured.');

            return self::SUCCESS;
        }

        foreach ($results as $r) {
            $this->line(sprintf('  %-12s %-8s legs=%d strikes=%d', $r['underlying'], $r['status'], $r['legs'], $r['strikes']));
        }

        return self::SUCCESS;
    }
}
