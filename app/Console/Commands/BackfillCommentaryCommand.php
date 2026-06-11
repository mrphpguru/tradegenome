<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Contracts\CommentaryEngine;
use App\Domain\MarketData\Services\Commentary\CommentarySnapshotRecorder;
use App\Domain\MarketData\Services\OptionChainMigration;
use Illuminate\Console\Command;

/**
 * MD-3 Phase 4B — backfill a commentary snapshot for EVERY captured frame of past
 * sessions, turning the capture archive into a historical signal dataset for replay
 * validation. Idempotent per (instrument, capture).
 */
class BackfillCommentaryCommand extends Command
{
    protected $signature = 'market:backfill-commentary {--date= : Single trade date (default all)} {--instrument=}';

    protected $description = 'Generate + store commentary for every captured frame (replay-validation dataset).';

    public function handle(OptionChainMigration $migration, CommentaryEngine $engine, CommentarySnapshotRecorder $recorder): int
    {
        $instruments = $this->option('instrument')
            ? [strtoupper($this->option('instrument'))]
            : collect(config('marketdata.capture.underlyings', []))->pluck('name')->all();

        $total = 0;
        foreach ($instruments as $instrument) {
            $dates = $this->option('date') ? collect([$this->option('date')]) : $migration->availableDates($instrument);

            foreach ($dates as $date) {
                $n = 0;
                foreach ($migration->frames($instrument, $date) as $frame) {
                    $view = $migration->asOf($instrument, $frame['id']);
                    if ($view === null) {
                        continue;
                    }
                    $recorder->record($view, $engine->generate($view));
                    $n++;
                }
                if ($n > 0) {
                    $this->line(sprintf('  %-12s %s  %d frames', $instrument, $date, $n));
                    $total += $n;
                }
            }
        }

        $this->info("Backfilled {$total} commentary snapshots.");

        return self::SUCCESS;
    }
}
