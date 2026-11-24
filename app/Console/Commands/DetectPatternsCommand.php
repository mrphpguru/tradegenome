<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Services\OptionChainMigration;
use App\Domain\MarketData\Services\PatternDetection;
use Illuminate\Console\Command;

/**
 * MD-3 Phase 4C — evaluate every captured frame against the pattern library and record
 * occurrences with forward outcomes. Builds the historical pattern-evidence dataset.
 */
class DetectPatternsCommand extends Command
{
    protected $signature = 'market:detect-patterns {--date= : Single trade date} {--days= : Only the newest N captured trade dates per instrument (the nightly run)} {--instrument=}';

    protected $description = 'Detect OI patterns across captured frames and record occurrences (MD-3).';

    public function handle(OptionChainMigration $migration, PatternDetection $detection): int
    {
        $instruments = $this->option('instrument')
            ? [strtoupper($this->option('instrument'))]
            : collect(config('marketdata.capture.underlyings', []))->pluck('name')->all();

        $total = 0;
        foreach ($instruments as $instrument) {
            $dates = $this->option('date') ? collect([$this->option('date')]) : $migration->availableDates($instrument);
            // Nightly: only the newest days (24 Nov 2026: the full re-scan of every day ran 7 h 50 m with 3.2 GB, longer
            // each night). Older days are already recorded; the command is idempotent, so a full re-scan by hand is safe.
            if ($this->option('days') !== null && ! $this->option('date')) {
                $dates = $dates->take(max(1, (int) $this->option('days')));
            }

            foreach ($dates as $date) {
                $n = 0;
                foreach ($migration->frames($instrument, $date) as $frame) {
                    $view = $migration->asOf($instrument, $frame['id']);
                    if ($view !== null) {
                        $n += $detection->record($instrument, \App\Domain\MarketData\Models\OptionChainCapture::find($frame['id']), $view);
                    }
                }
                if ($n > 0) {
                    $this->line(sprintf('  %-12s %s  %d occurrences', $instrument, $date, $n));
                    $total += $n;
                }
            }
        }

        $this->info("Recorded {$total} pattern occurrences.");

        return self::SUCCESS;
    }
}
