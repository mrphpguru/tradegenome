<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Services\KotakScripMasterImporter;
use App\Domain\MarketData\Services\KotakScripMasterSource;
use Throwable;
use Illuminate\Console\Command;

/**
 * Populate / refresh instrument_master with Kotak's instrument universe
 * (source='kotak'). Needs the sidecar running + connected (the file-paths call
 * uses the Kotak session); the per-segment CSVs are then downloaded directly.
 * Kotak tokens power live Quotes/websocket, so this is the prerequisite for KN-2.
 */
class SyncKotakInstrumentsCommand extends Command
{
    protected $signature = 'instruments:sync-kotak
        {--segments= : Comma-separated Kotak segments (default nse_cm,nse_fo,bse_cm,bse_fo,mcx_fo)}';

    protected $description = 'Sync the instrument master from the Kotak scrip master (source=kotak).';

    public function handle(KotakScripMasterSource $source, KotakScripMasterImporter $importer): int
    {
        $segments = $this->option('segments')
            ? array_map('trim', explode(',', (string) $this->option('segments')))
            : KotakScripMasterImporter::DEFAULT_SEGMENTS;

        $this->info('Fetching Kotak scrip-master paths via sidecar…');

        try {
            $urls = $source->urlsForSegments($segments);
        } catch (Throwable $e) {
            $this->error('Could not get scrip-master paths: '.$e->getMessage());
            $this->warn('Is the sidecar running and connected? Try `php artisan kotak:status`.');

            return self::FAILURE;
        }

        if ($urls === []) {
            $this->error('No matching segment CSVs found for: '.implode(', ', $segments));

            return self::FAILURE;
        }

        $total = 0;
        foreach ($urls as $segment => $url) {
            $this->line("Importing {$segment}…");
            try {
                $total += $importer->import($source->rows($url));
            } catch (Throwable $e) {
                $this->warn("  {$segment} failed: ".$e->getMessage());
            }
        }

        $this->info("Imported {$total} Kotak instruments.");
        $this->table(
            ['exchange', 'instruments'],
            InstrumentMaster::query()
                ->where('source', KotakScripMasterImporter::SOURCE)
                ->selectRaw('exchange, count(*) as instruments')
                ->groupBy('exchange')
                ->orderBy('exchange')
                ->get()
                ->map(fn ($r) => [$r->exchange, $r->instruments])
                ->all(),
        );

        return self::SUCCESS;
    }
}
