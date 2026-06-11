<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Contracts\CommentaryEngine;
use App\Domain\MarketData\Services\Commentary\CommentarySnapshotRecorder;
use App\Domain\MarketData\Services\OptionChainMigration;
use Illuminate\Console\Command;

/**
 * MD-3 Phase 2 — build the migration view + commentary for each tracked instrument
 * and store a commentary snapshot (for replay/validation). Scheduled through the day;
 * idempotent per latest capture.
 */
class SnapshotCommentaryCommand extends Command
{
    protected $signature = 'market:snapshot-commentary {--instrument= : Only this underlying}';

    protected $description = 'Generate + store OI-migration commentary snapshots (MD-3).';

    public function handle(OptionChainMigration $migration, CommentaryEngine $engine, CommentarySnapshotRecorder $recorder): int
    {
        $instruments = $this->option('instrument')
            ? [strtoupper($this->option('instrument'))]
            : collect(config('marketdata.capture.underlyings', []))->pluck('name')->all();

        foreach ($instruments as $instrument) {
            $view = $migration->today($instrument);
            if ($view === null) {
                $this->line("  {$instrument}: no baseline/capture yet — skipped");

                continue;
            }

            $result = $engine->generate($view);
            $recorder->record($view, $result);

            $this->line(sprintf(
                '  %-12s %-32s bull %d / bear %d · conf %d%%',
                $instrument, $result->headline, $view->score->bull, $view->score->bear, $result->confidence,
            ));
        }

        return self::SUCCESS;
    }
}
