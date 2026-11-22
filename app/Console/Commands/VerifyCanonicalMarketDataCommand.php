<?php

namespace App\Console\Commands;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Enums\BarGrade;
use App\Domain\MarketData\Acquisition\Services\BarWriter;
use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * G1–G10 — the acceptance gates the canonical store must pass before any legacy table is
 * truncated. Read-only apart from G6/G7, which write and then remove a single probe bar on a
 * synthetic far-future instant so they exercise the real writer rather than a mock.
 *
 * @see docs/api-work/11_CLEAN_DATA_RESET_PLAN.md §5
 */
final class VerifyCanonicalMarketDataCommand extends Command
{
    protected $signature = 'market:verify-canonical';

    protected $description = 'Run the G1-G10 canonical market-data acceptance gates';

    /** @var list<array{id: string, name: string, pass: bool, detail: string}> */
    private array $results = [];

    public function handle(BarWriter $writer): int
    {
        $this->g1();
        $this->g2();
        $this->g3();
        $this->g4();
        $this->g5();
        $this->g6and7($writer);
        $this->g8();
        $this->g9();
        $this->g10();

        $this->newLine();
        foreach ($this->results as $r) {
            $this->line(sprintf('  %s %-4s %-52s %s',
                $r['pass'] ? '<info>PASS</info>' : '<error>FAIL</error>', $r['id'], $r['name'], $r['detail']));
        }

        $failed = count(array_filter($this->results, fn ($r) => ! $r['pass']));
        $this->newLine();
        $this->line($failed === 0
            ? '<info>All gates pass. Legacy truncation is technically unblocked — it still requires explicit authorization.</info>'
            : "<error>{$failed} gate(s) failed. Truncation must not proceed.</error>");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function record(string $id, string $name, bool $pass, string $detail): void
    {
        $this->results[] = compact('id', 'name', 'pass', 'detail');
    }

    private function g1(): void
    {
        $r = DB::selectOne('SELECT COUNT(*) n, COUNT(DISTINCT instrument_id) instruments,
            MIN(ts_utc) mn, MAX(ts_utc) mx FROM instrument_bars');
        $this->record('G1', 'Fresh canonical collection works end-to-end', ($r->n ?? 0) > 0,
            number_format($r->n).' bars over '.$r->instruments.' instruments, '.$r->mn.' .. '.$r->mx);
    }

    private function g2(): void
    {
        $bad = DB::selectOne("SELECT COUNT(*) n FROM instrument_bars b
            JOIN instruments i ON i.id=b.instrument_id
            WHERE i.kind NOT IN ('index','spot','equity','future')");
        $idx = DB::selectOne("SELECT COUNT(DISTINCT b.instrument_id) n FROM instrument_bars b
            JOIN instruments i ON i.id=b.instrument_id WHERE i.kind='index'");
        $this->record('G2', 'Index bars hit the correct canonical instrument', (int) $bad->n === 0,
            $idx->n.' index instruments carry bars; '.$bad->n.' bars on a non-tradeable kind');
    }

    private function g3(): void
    {
        $rows = DB::select("SELECT u.symbol, COUNT(DISTINCT b.instrument_id) contracts,
              COUNT(DISTINCT i.expiry_date) expiries
            FROM instrument_bars b
            JOIN instruments i ON i.id=b.instrument_id
            JOIN underlyings u ON u.id=i.underlying_id
            WHERE i.kind='future' GROUP BY u.symbol");
        $multi = array_filter($rows, fn ($r) => $r->contracts >= 2 && $r->contracts === $r->expiries);
        $mismatch = array_filter($rows, fn ($r) => $r->contracts !== $r->expiries);
        $this->record('G3', 'Every dated future has its own instrument + expiry',
            $rows !== [] && $mismatch === [],
            count($rows).' underlyings with futures bars, '.count($multi).' carrying >=2 distinct expiries'
            .($mismatch !== [] ? ', '.count($mismatch).' with contract/expiry mismatch' : ''));
    }

    private function g4(): void
    {
        $cont = DB::selectOne("SELECT COUNT(*) n FROM instrument_bars b
            JOIN instruments i ON i.id=b.instrument_id WHERE i.kind='continuous_future'");
        $this->record('G4', 'No stored front pseudo-instrument', (int) $cont->n === 0,
            $cont->n.' bars on a continuous_future instrument (must be 0)');
    }

    private function g5(): void
    {
        // One authoritative timestamp: instrument_bars has exactly one time column, and every bar
        // must fall inside its venue session expressed in UTC.
        $cols = collect(\Schema::getColumnListing('instrument_bars'))
            ->filter(fn ($c) => str_contains($c, 'ts') || $c === 'time')->values()->all();

        $outside = DB::selectOne("SELECT COUNT(*) n FROM instrument_bars b
            JOIN instruments i ON i.id=b.instrument_id
            JOIN exchange_segments s ON s.id=i.exchange_segment_id
            JOIN exchanges e ON e.id=s.exchange_id
            WHERE TIME(b.ts_utc) < SUBTIME(s.session_open, '05:30:00')
               OR TIME(b.ts_utc) > SUBTIME(s.session_close, '05:30:00')");

        $this->record('G5', 'One authoritative UTC timestamp',
            $cols === ['ts_utc'] && (int) $outside->n === 0,
            'time columns='.implode(',', $cols).'; '.number_format((int) $outside->n).' bars outside the venue session in UTC');
    }

    private function g6and7(BarWriter $writer): void
    {
        $instrument = Instrument::query()->whereIn('id',
            DB::table('instrument_bars')->distinct()->pluck('instrument_id'))->first();

        if ($instrument === null) {
            $this->record('G6', 'Identical duplicates idempotent', false, 'no instrument with bars to probe');
            $this->record('G7', 'Conflicting duplicates never silently overwrite', false, 'no instrument to probe');

            return;
        }

        // A far-PAST instant: no provider will deliver it, so the probe cannot collide with real
        // data, and — unlike a future instant — the bar is long finalized, which is the state G7
        // is actually about. A 2099 probe silently tested the restatement window instead.
        $ts = CarbonImmutable::parse('1990-01-01 00:00:00', 'UTC');
        $bar = new Bar($ts, 100.0, 101.0, 99.0, 100.5, 10.0, null);

        try {
            $first = $writer->write($instrument, Granularity::M1, 'probe', BarGrade::ObservedPrimary, [$bar]);
            $second = $writer->write($instrument, Granularity::M1, 'probe', BarGrade::ObservedPrimary, [$bar]);
            $this->record('G6', 'Identical duplicates idempotent',
                $first->counts->inserted === 1 && $second->counts->inserted === 0 && ! $second->hasConflicts(),
                'insert then re-write: inserted '.$first->counts->inserted.' then '.$second->counts->inserted.', conflicts '.count($second->conflicts));

            $conflicting = new Bar($ts, 100.0, 101.0, 99.0, 999.0, 10.0, null);
            $third = $writer->write($instrument, Granularity::M1, 'probe', BarGrade::ObservedPrimary, [$conflicting]);
            $stored = DB::table('instrument_bars')
                ->where('instrument_id', $instrument->id)->where('granularity', 'm1')
                ->where('ts_utc', $ts->format('Y-m-d H:i:s'))->value('close');

            $this->record('G7', 'Conflicting duplicates never silently overwrite',
                $third->hasConflicts() && abs((float) $stored - 100.5) < 0.0001 && $third->restated === 0,
                'finalized bar: conflict reported='.($third->hasConflicts() ? 'yes' : 'NO')
                .', restated='.$third->restated.', stored close unchanged at '.$stored);

            // G7b — the approved bounded-restatement rule: a bar still inside its finalization
            // window is CORRECTED and the correction is recorded in `revision`.
            $forming = CarbonImmutable::now('UTC')->startOfMinute();
            try {
                $writer->write($instrument, Granularity::M1, 'probe', BarGrade::ObservedPrimary,
                    [new Bar($forming, 100.0, 101.0, 99.0, 100.5, 10.0, null)]);
                $restate = $writer->write($instrument, Granularity::M1, 'probe', BarGrade::ObservedPrimary,
                    [new Bar($forming, 100.0, 102.0, 99.0, 101.5, 20.0, null)]);
                $row = DB::table('instrument_bars')
                    ->where('instrument_id', $instrument->id)->where('granularity', 'm1')
                    ->where('ts_utc', $forming->format('Y-m-d H:i:s'))->first();

                $this->record('G7b', 'Forming bars restate with a recorded revision',
                    $restate->restated === 1 && ! $restate->hasConflicts() && (int) $row->revision === 1,
                    'restated='.$restate->restated.', revision='.($row->revision ?? 'n/a')
                    .', close='.($row->close ?? 'n/a'));
            } finally {
                DB::table('instrument_bars')
                    ->where('instrument_id', $instrument->id)
                    ->where('ts_utc', $forming->format('Y-m-d H:i:s'))->delete();
            }
        } finally {
            DB::table('instrument_bars')
                ->where('instrument_id', $instrument->id)
                ->where('ts_utc', $ts->format('Y-m-d H:i:s'))->delete();
        }
    }

    private function g8(): void
    {
        // Both paths converge only if one writer owns the table. Any second raw writer is a defect.
        $rawWriters = [];
        foreach (['app/Domain', 'app/Console'] as $dir) {
            $hits = shell_exec('grep -rln "instrument_bars\x27)->\\(upsert\\|insert\\)" '
                .base_path($dir).' 2>/dev/null');
            foreach (array_filter(explode("\n", (string) $hits)) as $f) {
                if (! str_contains($f, 'BarWriter.php')) {
                    $rawWriters[] = basename($f);
                }
            }
        }
        $granVocab = DB::table('instrument_bars')->distinct()->pluck('granularity')->sort()->values()->all();
        $mixed = array_diff($granVocab, array_map(fn ($g) => $g->value, Granularity::cases()));

        $this->record('G8', 'Backfill and live converge on one writer/table',
            $rawWriters === [] && $mixed === [],
            ($rawWriters === [] ? 'BarWriter is the only writer' : 'raw writers: '.implode(',', $rawWriters))
            .'; granularities='.implode('/', $granVocab));
    }

    private function g9(): void
    {
        // Every instrument carrying bars must be reachable from an ACTIVE collection policy.
        $unauthorised = DB::select("
            SELECT u.symbol, i.kind, COUNT(*) bars
            FROM instrument_bars b
            JOIN instruments i ON i.id=b.instrument_id
            JOIN underlyings u ON u.id=i.underlying_id
            WHERE NOT EXISTS (
              SELECT 1 FROM collection_policies cp
              JOIN products p ON p.id=cp.scope_id AND cp.scope_type='product'
              WHERE p.underlying_id=i.underlying_id AND cp.is_active=1 AND cp.fact_type='bars'
                AND (cp.scope_id = i.product_id OR i.product_id IS NULL)
            )
            GROUP BY u.symbol, i.kind ORDER BY bars DESC");

        $total = array_sum(array_map(fn ($r) => (int) $r->bars, $unauthorised));
        $detail = $unauthorised === []
            ? 'every bar traces to an active bars policy'
            : number_format($total).' bars without an active policy: '
              .implode(', ', array_map(fn ($r) => $r->symbol.'/'.$r->kind.'('.number_format((int) $r->bars).')',
                  array_slice($unauthorised, 0, 6)));

        $this->record('G9', 'Collection only where collection_policies enables it', $unauthorised === [], $detail);
    }

    private function g10(): void
    {
        $readers = shell_exec('grep -rln "table(.market_candles.)\\|MarketCandle::" '
            .base_path('app/Domain/Dataset/Readers').' 2>/dev/null');
        $legacyReaders = array_map('basename', array_filter(explode("\n", (string) $readers)));

        $this->record('G10', 'DatasetQuery/backtest reads the canonical store', $legacyReaders === [],
            $legacyReaders === []
                ? 'no Dataset reader touches market_candles'
                : 'still reading legacy: '.implode(', ', $legacyReaders));
    }
}
