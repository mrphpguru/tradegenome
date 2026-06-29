<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\Acquisition\Services\CandleSyncService;
use App\Domain\MarketData\Acquisition\Services\DataHealthReport;
use App\Domain\MarketData\Acquisition\Services\GapRepairer;
use App\Domain\MarketData\Acquisition\Services\GapScanner;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Services\InstrumentRegistry;
use App\Domain\MarketData\Identity\Services\TradingCalendarBootstrapper;
use Illuminate\Console\Command;

/**
 * One command to take a new market from nothing to fully operational, orchestrating the existing
 * platform capabilities end to end:
 *
 *   identity + mapping + watch_set  (watch:onboard)
 *     → sync (backfill)             (CandleSyncService)
 *     → calendar bootstrap          (TradingCalendarBootstrapper)
 *     → gap scan                    (GapScanner)
 *     → gap repair                  (GapRepairer)
 *     → health                      (DataHealthReport)
 *     → DONE
 *
 * Adds no new infrastructure — it composes capabilities that are each already tested. Expanding a
 * market is now a single configuration-driven command.
 */
class MarketOnboardCommand extends Command
{
    protected $signature = 'market:onboard
        {underlying : Canonical underlying symbol, e.g. GOLD}
        {--exchange=NSE} {--segment=NSE_IDX} {--kind=index} {--asset=index}
        {--timeframes=m1,d1} {--provider=smartapi} {--years=5} {--master=}
        {--session-open=} {--session-close=}
        {--max-chunks=3 : Chunks to backfill this run} {--repair-max=10 : Gaps to repair this run}';

    protected $description = 'Take a new market from zero to operational in one command (identity → sync → calendar → gaps → health).';

    public function handle(
        InstrumentRegistry $registry,
        CandleSyncService $engine,
        TradingCalendarBootstrapper $calendar,
        GapScanner $scanner,
        GapRepairer $repairer,
        DataHealthReport $health,
    ): int {
        $underlying = strtoupper((string) $this->argument('underlying'));
        $kind = (string) $this->option('kind');
        $segmentCode = strtoupper((string) $this->option('segment'));
        $asset = (string) $this->option('asset');

        // 1) Identity + provider mapping + watch_set (reuse the onboarding tool).
        $this->line("① Identity + mapping + watch_set …");
        if ($this->call('watch:onboard', [
            'underlying' => $underlying,
            '--exchange' => $this->option('exchange'), '--segment' => $segmentCode,
            '--kind' => $kind, '--asset' => $asset, '--timeframes' => $this->option('timeframes'),
            '--provider' => $this->option('provider'), '--years' => $this->option('years'),
            '--master' => $this->option('master'),
        ]) !== self::SUCCESS) {
            $this->error('Onboarding (identity/watch) failed.');

            return self::FAILURE;
        }

        $instrument = $registry->findByCanonicalKey($registry->canonicalKey($segmentCode, $underlying, $kind));
        if ($instrument === null) {
            $this->error('Could not resolve the onboarded instrument.');

            return self::FAILURE;
        }

        // Ensure the segment has a session window (needed for completeness/expected-bars).
        $segment = $instrument->segment;
        if ($segment->session_open === null) {
            $segment->update([
                'session_open' => $this->option('session-open') ?: ($asset === 'commodity' ? '09:00:00' : '09:15:00'),
                'session_close' => $this->option('session-close') ?: ($asset === 'commodity' ? '23:30:00' : '15:30:00'),
            ]);
        }

        // 2) Sync (bounded backfill — repeat the command to go deeper).
        $this->line('② Sync (backfill) …');
        foreach ($engine->sync($instrument->id, (int) $this->option('max-chunks')) as $run) {
            $this->line("   {$run->timeframe}: fetched {$run->rows_fetched} · inserted {$run->rows_inserted} · {$run->status}");
        }

        // 3) Calendar bootstrap (so the new segment can self-monitor completeness).
        $days = $calendar->bootstrap($segment->fresh());
        $this->line("③ Calendar: {$days} trading day(s) for {$segmentCode}.");

        // 4) Gap scan (per watch unit of this instrument).
        $open = 0;
        foreach (WatchSetEntry::where('instrument_id', $instrument->id)->get() as $entry) {
            $open += $scanner->scan($entry)['open'];
        }
        $this->line("④ Gap scan: {$open} open gap(s).");

        // 5) Repair a bounded batch.
        $r = $repairer->repair((int) $this->option('repair-max'));
        $this->line("⑤ Repair: {$r['filled']} filled · {$r['unfillable']} unfillable · {$r['still_open']} still open.");

        // 6) Health.
        $this->line('⑥ Health:');
        $rows = array_values(array_filter($health->forAll(), fn ($row) => $row->instrument === $underlying));
        $this->table(
            ['Instrument', 'TF', 'Coverage', 'Complete%', 'Missing', 'Open', 'Health'],
            array_map(fn ($row) => [
                $row->instrument, $row->timeframe, ($row->coverageStart ?? '—').' → '.($row->coverageEnd ?? '—'),
                number_format($row->completenessPct, 2), $row->missingSessions, $row->openGaps, strtoupper($row->health),
            ], $rows),
        );

        $this->info("✓ {$underlying} onboarded and operational — available to every consumer. DONE.");

        return self::SUCCESS;
    }
}
