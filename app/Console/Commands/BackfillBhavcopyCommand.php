<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Services\BhavcopyBackfillService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * MD-2 ③ — backfill the option-chain archive from exchange EOD bhavcopy over a date
 * range. One source='bhavcopy' capture per underlying per trading day (nearest
 * expiry, auto-roll). Idempotent; --overwrite replaces existing rows.
 */
class BackfillBhavcopyCommand extends Command
{
    protected $signature = 'market:backfill-bhavcopy
        {--from= : Start date Y-m-d (default 7 days ago)}
        {--to= : End date Y-m-d (default today)}
        {--underlying=* : Restrict to these underlyings (default all configured)}
        {--overwrite : Replace existing bhavcopy captures}';

    protected $description = 'Backfill historical EOD option-chain OI from exchange bhavcopy (MD-2).';

    public function handle(BhavcopyBackfillService $service): int
    {
        $from = CarbonImmutable::parse($this->option('from') ?: CarbonImmutable::now()->subDays(7)->toDateString());
        $to = CarbonImmutable::parse($this->option('to') ?: CarbonImmutable::now()->toDateString());

        if ($from->gt($to)) {
            $this->error('--from must be on or before --to.');

            return self::FAILURE;
        }

        $only = $this->option('underlying') ?: null;

        $this->info("Backfilling {$from->toDateString()} → {$to->toDateString()}…");
        $results = $service->backfill($from, $to, $only, (bool) $this->option('overwrite'));

        $byStatus = collect($results)->countBy('status');
        $ok = collect($results)->where('status', 'ok');

        foreach ($ok->sortBy('date') as $r) {
            $this->line(sprintf('  %s  %-12s %d strikes', $r['date'], $r['underlying'], $r['strikes']));
        }

        $this->newLine();
        $this->info('Summary: '.$byStatus->map(fn ($n, $s) => "{$s}={$n}")->implode('  '));

        return self::SUCCESS;
    }
}
