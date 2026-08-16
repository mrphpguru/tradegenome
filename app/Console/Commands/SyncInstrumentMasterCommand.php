<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Services\ScripMasterSyncService;
use Illuminate\Console\Command;

/**
 * Refresh the instrument master from every provider's scrip/symbol master. Idempotent upsert, safe
 * to re-run daily as contracts roll.
 *
 * This used to be SmartAPI-only, which is how the master drifted: Kotak refreshed through a
 * separate command that nobody ran on a schedule, and Fyers had no importer at all. Providers are
 * synced independently, so one being unreachable costs that provider rather than the run.
 *
 *   php artisan instruments:sync                 # all providers
 *   php artisan instruments:sync --provider=fyers
 */
class SyncInstrumentMasterCommand extends Command
{
    protected $signature = 'instruments:sync
        {--provider= : smartapi | kotak | fyers (default: all)}
        {--auto : Mark this run as automatic (the scheduler passes this; a human clicking does not)}';

    protected $description = 'Sync the instrument master from every provider (SmartAPI, Kotak Neo, Fyers).';

    public function handle(ScripMasterSyncService $sync): int
    {
        $provider = $this->option('provider');

        if ($provider !== null && ! in_array($provider, ScripMasterSyncService::PROVIDERS, true)) {
            $this->error('Unknown provider. Expected one of: '.implode(', ', ScripMasterSyncService::PROVIDERS));

            return self::FAILURE;
        }

        $providers = $provider !== null ? [$provider] : ScripMasterSyncService::PROVIDERS;
        $results = [];
        $failed = 0;

        foreach ($providers as $key) {
            $this->line("Syncing {$sync->label($key)}…");
            $result = $sync->sync($key, $this->option("auto")
                ? ScripMasterSyncService::TRIGGER_AUTO
                : ScripMasterSyncService::TRIGGER_MANUAL);

            $result['ok'] ? $this->info('  '.$result['message']) : $this->error('  '.$result['message']);
            $failed += $result['ok'] ? 0 : 1;

            $results[] = [
                $sync->label($key),
                $result['ok'] ? 'ok' : 'FAILED',
                number_format($result['rows']),
                number_format($result['after']),
                $result['seconds'].'s',
            ];
        }

        $this->table(['Provider', 'Result', 'Processed', 'In master', 'Took'], $results);

        // Non-zero only if EVERY provider failed: a partial refresh is still a useful one, and a
        // scheduler alert should mean "the master is not updating" rather than "one broker is down".
        return $failed === count($providers) ? self::FAILURE : self::SUCCESS;
    }
}
