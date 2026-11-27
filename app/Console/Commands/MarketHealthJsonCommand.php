<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Services\CandleHealth;
use App\Domain\MarketData\Services\ContractRollHealth;
use App\Domain\MarketData\Services\FeedHealth;
use App\Domain\MarketData\Services\FuturesQuoteHealth;
use App\Domain\MarketData\Services\SchedulerHealth;
use Illuminate\Console\Command;
use Throwable;

/**
 * What the market-data pages show (Candle Capture Monitor, Scheduler Health, Feed Status), as JSON for the Feed Guard
 * (docs/api-work/17): the guard watches exactly what the pages watch, from the same services — no second set of rules.
 */
class MarketHealthJsonCommand extends Command
{
    protected $signature = 'market:health-json';

    protected $description = 'Print the market-data pages\' health as JSON for the Feed Guard';

    public function handle(CandleHealth $candles, SchedulerHealth $scheduler, FeedHealth $feeds, FuturesQuoteHealth $quotes, ContractRollHealth $contracts): int
    {
        $out = [];
        $out['candles'] = $this->section(fn () => array_map(fn ($r) => ['name' => $r['name'], 'key' => $r['key'] ?? null, 'status' => $r['status'],
            'open' => (bool) $r['open'], 'holiday' => $r['holiday'] ?? null, 'age' => $r['age'], 'today' => $r['todayBars'], 'expected' => $r['expected']],
            $candles->snapshot()['rows']));
        $out['scheduler'] = $this->section(fn () => array_values(array_map(fn ($j) => ['command' => $j['command'], 'status' => $j['status']],
            array_filter($scheduler->snapshot()['jobs'], fn ($j) => $j['status'] === 'stalled'))));
        $out['feeds'] = $this->section(fn () => array_map(fn ($p) => ['key' => $p['key'], 'label' => $p['label'] ?? $p['key'],
            'status' => $p['status']], $feeds->snapshot()['providers']));
        // per-expiry futures quotes (OI, depth, circuit; not backfillable) and missing front-month contracts (27 Nov 2026)
        try {
            $q = $quotes->snapshot();
            $out['futures_quotes'] = ['ok' => true, 'rows' => $q['sessions'], 'missing' => $q['missing'], 'last_error' => $q['last_error']];
        } catch (Throwable $e) {
            $out['futures_quotes'] = ['ok' => false, 'error' => substr($e->getMessage(), 0, 200), 'rows' => [], 'missing' => []];
        }
        // the contract roll, as the control panel defines it (owner 27 Nov 2026: the Feed Guard watches this job)
        try {
            $out['contracts'] = ['ok' => true] + $contracts->snapshot();
        } catch (Throwable $e) {
            $out['contracts'] = ['ok' => false, 'error' => substr($e->getMessage(), 0, 200)];
        }
        $this->line((string) json_encode($out, JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    private function section(callable $fn): array
    {
        try {
            return ['ok' => true, 'rows' => $fn()];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => substr($e->getMessage(), 0, 200), 'rows' => []];
        }
    }
}
