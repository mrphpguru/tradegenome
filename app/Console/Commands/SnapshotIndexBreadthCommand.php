<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Services\IndexBreadthSnapshotRecorder;
use Illuminate\Console\Command;

/**
 * MF-23 (Phase 0) — periodically persist advance/decline breadth so it accrues history instead of
 * being computed live and discarded. Indices limited to what index_constituents.json covers today
 * (NIFTY, BANKNIFTY) — extending coverage is a constituent-file addition, not a code change.
 */
class SnapshotIndexBreadthCommand extends Command
{
    protected $signature = 'market:snapshot-breadth';

    protected $description = 'Persist current index breadth (advances/declines/unchanged) for the tracked baskets.';

    private const INDICES = ['NIFTY', 'BANKNIFTY'];

    public function handle(IndexBreadthSnapshotRecorder $recorder): int
    {
        foreach (self::INDICES as $index) {
            $snapshot = $recorder->snapshot($index);
            $this->line($snapshot !== null
                ? sprintf('%-11s adv=%d dec=%d unch=%d quoted=%d/%d', $index, $snapshot->advances, $snapshot->declines, $snapshot->unchanged, $snapshot->quoted, $snapshot->total)
                : sprintf('%-11s no quotes — skipped', $index));
        }

        return self::SUCCESS;
    }
}
