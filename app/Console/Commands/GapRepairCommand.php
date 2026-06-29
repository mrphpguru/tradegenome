<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\GapRepairer;
use Illuminate\Console\Command;

/**
 * Automatic repair workflow: re-fetch each open data_gap's day through the provider adapter and
 * re-check. Fills what the source has; marks `unfillable` what it doesn't (so the platform stops
 * retrying forever). Idempotent; safe to schedule.
 */
class GapRepairCommand extends Command
{
    protected $signature = 'market:gap-repair {--max=50 : Max gaps to attempt this run}';

    protected $description = 'Repair open data_gaps by re-fetching from the provider; mark unfillable when the source has no data.';

    public function handle(GapRepairer $repairer): int
    {
        $r = $repairer->repair((int) $this->option('max'));
        $this->info("Gap repair: {$r['attempted']} attempted · {$r['filled']} filled · {$r['unfillable']} unfillable · {$r['still_open']} still open.");

        return self::SUCCESS;
    }
}
