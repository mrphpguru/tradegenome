<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\DataHealthReport;
use Illuminate\Console\Command;

/**
 * The platform's self-monitoring report: per instrument/timeframe — coverage, completeness %,
 * missing sessions, last sync, checkpoint + gap status, provider, overall health.
 */
class DataHealthCommand extends Command
{
    protected $signature = 'market:data-health';

    protected $description = 'Report market-data health per instrument/timeframe (coverage, completeness, gaps, sync status).';

    public function handle(DataHealthReport $report): int
    {
        $rows = $report->forAll();
        if ($rows === []) {
            $this->warn('Watch set is empty — nothing to report.');

            return self::SUCCESS;
        }

        $this->table(
            ['Instrument', 'TF', 'Provider', 'Coverage', 'Complete%', 'MissSess', 'MissBars', 'Open', 'Unfill', 'Last sync', 'Health'],
            array_map(fn ($r) => [
                $r->instrument, $r->timeframe, $r->provider,
                ($r->coverageStart ?? '—').' → '.($r->coverageEnd ?? '—'),
                number_format($r->completenessPct, 2),
                $r->missingSessions, number_format($r->missingBars), $r->openGaps, $r->unfillableGaps,
                $r->lastSyncedTs ?? '—',
                strtoupper($r->health),
            ], $rows),
        );

        return self::SUCCESS;
    }
}
