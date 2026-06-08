<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Services\ScripMasterImporter;
use App\Domain\MarketData\Services\SmartApiScripMasterSource;
use Illuminate\Console\Command;
use Throwable;

/**
 * MD-1: populate / refresh the instrument master from SmartAPI's public scrip
 * master (no API key). Idempotent upsert — safe to re-run (e.g. daily, as expiries
 * roll). Defaults to NSE/BSE/MCX + their F&O segments.
 */
class SyncInstrumentMasterCommand extends Command
{
    protected $signature = 'instruments:sync
        {--segments= : Comma-separated exch_seg list (default NSE,NFO,BSE,BFO,MCX)}';

    protected $description = 'Sync the instrument master from the SmartAPI scrip master.';

    public function handle(SmartApiScripMasterSource $source, ScripMasterImporter $importer): int
    {
        $segments = $this->option('segments')
            ? array_map('trim', explode(',', (string) $this->option('segments')))
            : ScripMasterImporter::DEFAULT_SEGMENTS;

        $this->info('Fetching scrip master…');

        try {
            $rows = $source->fetch();
        } catch (Throwable $e) {
            $this->error('Fetch failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Fetched '.count($rows).' rows; importing segments: '.implode(', ', $segments).'…');

        $imported = $importer->import($rows, $segments);

        $this->info("Imported {$imported} instruments.");
        $this->table(
            ['exchange', 'instruments'],
            InstrumentMaster::query()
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
