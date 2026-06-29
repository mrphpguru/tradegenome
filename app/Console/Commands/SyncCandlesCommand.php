<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\CandleSyncService;
use Illuminate\Console\Command;

/**
 * The canonical synchronization entry point (Acquisition Control Plane). Reads the watch_set,
 * resumes each unit from its checkpoint, fetches only the missing window through the provider
 * adapter, advances the checkpoint, and records a sync_run. No instrument- or provider-specific
 * logic lives here — the engine orchestrates; adapters provide. Idempotent and re-runnable;
 * a multi-year first backfill completes over repeated bounded runs.
 */
class SyncCandlesCommand extends Command
{
    protected $signature = 'market:sync-candles
        {--instrument= : Limit to one instrument_id}
        {--max-chunks=6 : Bounded chunks per entry per run (memory-flat; raise for a faster backfill)}';

    protected $description = 'Synchronize candles for the active watch set from each unit\'s checkpoint (canonical acquisition).';

    public function handle(CandleSyncService $engine): int
    {
        $runs = $engine->sync(
            $this->option('instrument') !== null ? (int) $this->option('instrument') : null,
            (int) $this->option('max-chunks'),
        );

        if ($runs === []) {
            $this->warn('Watch set is empty (no active entries) — add one with watch:onboard.');

            return self::SUCCESS;
        }

        foreach ($runs as $run) {
            $symbol = $run->instrument?->symbol ?? ('#'.$run->instrument_id);
            $this->line(sprintf(
                '  %-12s %-3s %-9s %-8s fetched=%-6d ins=%-6d dup=%-6d %s%s',
                $symbol, $run->timeframe, $run->provider, $run->kind,
                $run->rows_fetched, $run->rows_inserted, $run->duplicates,
                $run->status, $run->error ? ": {$run->error}" : '',
            ));
        }

        $this->info('Sync complete — '.count($runs).' unit(s); checkpoints + runs recorded.');

        return self::SUCCESS;
    }
}
