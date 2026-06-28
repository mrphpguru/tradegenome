<?php

namespace App\Console\Commands;

use App\Domain\Dataset\Models\MarketCandle;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Bulk historical backfill for the trader's watch set — NIFTY / BANKNIFTY (NSE index spot) and
 * NATURALGAS / CRUDEOIL (MCX front-month futures). Loops the configured instruments × granularities,
 * chunking intraday requests into windows SmartAPI will serve (its per-request cap is tight for
 * 1-min), and delegates each window to dataset:ingest-candles (idempotent upsert → re-runnable).
 *
 * The SmartAPI historical provider is a memoized singleton, so the whole run shares one login.
 */
class BackfillHistoryCommand extends Command
{
    protected $signature = 'dataset:backfill-history
        {--years=5 : How many years back from today to fetch}
        {--instrument= : Limit to one key: NIFTY|BANKNIFTY|NATURALGAS|CRUDEOIL}
        {--granularity= : Limit to one: d1|m1}
        {--chunk-days=30 : Window size (days) per intraday request — SmartAPI caps 1-min near this}';

    protected $description = 'Backfill years of daily + 1-min candles for the NIFTY/BANKNIFTY/NatGas/Crude watch set.';

    /** symbol = the InstrumentMaster symbol to resolve; front = MCX front-month futures. */
    private const INSTRUMENTS = [
        'NIFTY'      => ['symbol' => 'Nifty 50',   'exchange' => 'NSE', 'front' => false],
        'BANKNIFTY'  => ['symbol' => 'Nifty Bank', 'exchange' => 'NSE', 'front' => false],
        'NATURALGAS' => ['symbol' => 'NATURALGAS', 'exchange' => 'MCX', 'front' => true],
        'CRUDEOIL'   => ['symbol' => 'CRUDEOIL',   'exchange' => 'MCX', 'front' => true],
    ];

    public function handle(): int
    {
        // A multi-year 1-min backfill upserts millions of rows in one process; without this the
        // query log + retained objects grow until PHP segfaults. Disable the log and GC per chunk.
        @ini_set('memory_limit', '1024M');
        \Illuminate\Support\Facades\DB::connection()->disableQueryLog();

        $years = max(1, (int) $this->option('years'));
        $chunkDays = max(1, (int) $this->option('chunk-days'));
        $to = CarbonImmutable::now()->startOfDay();
        $from = $to->subYears($years);

        $keys = $this->option('instrument')
            ? [strtoupper((string) $this->option('instrument'))]
            : array_keys(self::INSTRUMENTS);
        $grans = $this->option('granularity') ? [(string) $this->option('granularity')] : ['d1', 'm1'];

        foreach ($keys as $key) {
            $spec = self::INSTRUMENTS[$key] ?? null;
            if ($spec === null) {
                $this->error("Unknown instrument [{$key}] — use NIFTY|BANKNIFTY|NATURALGAS|CRUDEOIL.");

                continue;
            }

            foreach ($grans as $gran) {
                // Daily fits a single request across years; 1-min must be chunked.
                $windows = $gran === 'd1' ? [[$from, $to]] : $this->chunks($from, $to, $chunkDays);
                $reqCount = count($windows);
                $this->line("→ {$key} {$gran}: {$from->toDateString()} → {$to->toDateString()} ({$reqCount} request(s))");

                $dry = 0;
                foreach ($windows as [$wFrom, $wTo]) {
                    $code = $this->callSilently('dataset:ingest-candles', array_filter([
                        'symbol' => $spec['symbol'],
                        '--exchange' => $spec['exchange'],
                        '--granularity' => $gran,
                        '--from' => $wFrom->toDateString(),
                        '--to' => $wTo->toDateString(),
                        '--front-month' => $spec['front'] ?: null,
                    ], fn ($v) => $v !== null));

                    if ($code !== self::SUCCESS) {
                        $dry++; // 0 candles or a transient miss — non-fatal, keep going
                    }
                    gc_collect_cycles(); // release the chunk's objects before the next request
                }

                [$rows, $lo, $hi] = $this->coverage($key, $gran);
                $note = $dry > 0 ? " ({$dry} empty window(s))" : '';
                $this->info("  ✓ {$key} {$gran}: {$rows} candles in DB, {$lo} → {$hi}{$note}");
            }
        }

        $this->newLine();
        $this->info('Backfill complete.');

        return self::SUCCESS;
    }

    /**
     * Split [from, to] into ≤chunkDays windows (inclusive, non-overlapping). Pure — unit-tested.
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function chunks(CarbonImmutable $from, CarbonImmutable $to, int $chunkDays): array
    {
        $windows = [];
        $cursor = $from;
        while ($cursor->lessThanOrEqualTo($to)) {
            $end = $cursor->addDays($chunkDays - 1);
            $windows[] = [$cursor, $end->greaterThan($to) ? $to : $end];
            $cursor = $end->addDay();
        }

        return $windows;
    }

    /** @return array{0:int,1:string,2:string} rows, first date, last date */
    private function coverage(string $instrument, string $granularity): array
    {
        $r = MarketCandle::where('instrument', $instrument)->where('granularity', $granularity)
            ->selectRaw('COUNT(*) n, MIN(ts) lo, MAX(ts) hi')->first();

        return [(int) $r->n, substr((string) $r->lo, 0, 10) ?: '—', substr((string) $r->hi, 0, 10) ?: '—'];
    }
}
