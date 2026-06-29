<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\GapScanner;
use Illuminate\Console\Command;

/**
 * Detect missing trading sessions across the watch set (calendar vs stored) and record them as
 * open data_gaps. Re-running marks now-present gaps as filled. Calendar-driven: weekends/holidays
 * are never flagged. Idempotent; safe to schedule daily after sync.
 */
class GapScanCommand extends Command
{
    protected $signature = 'market:gap-scan';

    protected $description = 'Scan the watch set for missing trading sessions and record open data_gaps.';

    public function handle(GapScanner $scanner): int
    {
        $r = $scanner->scanAll();
        $this->info("Gap scan: {$r['scanned']} session-days checked · {$r['open']} open gap(s) · {$r['filled']} newly filled.");

        return self::SUCCESS;
    }
}
