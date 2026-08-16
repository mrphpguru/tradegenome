<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Enums\CoverageStatus;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Services\SymbolCoverageReport;
use App\Domain\MarketData\MarketServices\PriceBasis;
use App\Domain\MarketData\Structure\Detection\BarNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * The coverage report must distinguish the four ways a symbol can fail, because they have different
 * owners: a missing identity is an identity job, missing bars are an acquisition job, and bars
 * sitting on an instrument nobody resolves to is a resolution defect that looks like both.
 */
class SymbolCoverageReportTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

    private SymbolCoverageReport $report;

    protected function setUp(): void
    {
        parent::setUp();

        $this->report = $this->app->make(SymbolCoverageReport::class);
    }

    /** RESOLVED — the symbol resolves to an instrument that holds real history. */
    public function test_a_symbol_with_canonical_bars_is_resolved(): void
    {
        $this->seedBars($this->seedCanonicalInstrument('NIFTY')->id, 5);

        $c = $this->report->forSymbol('NIFTY');

        $this->assertSame(CoverageStatus::Resolved, $c->status);
        $this->assertSame('NSE:NIFTY:INDEX', $c->canonicalKey);
        $this->assertSame('index', $c->kind);
        $this->assertSame(5, $c->m1Rows);
        $this->assertSame('2026-08-13 04:00:00', $c->earliest);
        $this->assertSame('2026-08-13 04:04:00', $c->latest);
        $this->assertTrue($c->status->isHealthy());
    }

    /** IDENTITY MISSING — nothing in the identity plane answers this symbol. */
    public function test_an_unknown_symbol_is_identity_missing(): void
    {
        $c = $this->report->forSymbol('NOSUCHSYMBOL');

        $this->assertSame(CoverageStatus::IdentityMissing, $c->status);
        $this->assertNull($c->canonicalKey);
        $this->assertSame(0, $c->m1Rows);
    }

    /** NO BARS — identity is correct, but nothing has ever been acquired for it. */
    public function test_a_resolvable_symbol_without_any_bars_reports_no_bars(): void
    {
        $this->seedCanonicalInstrument('BANKNIFTY');

        $c = $this->report->forSymbol('BANKNIFTY');

        $this->assertSame(CoverageStatus::NoBars, $c->status);
        $this->assertSame('NSE:BANKNIFTY:INDEX', $c->canonicalKey);
        $this->assertNull($c->barsFoundOn, 'no sibling holds bars either');
    }

    /**
     * A DECLARED index basis holds even when only the futures have data.
     *
     * This is the invariant the whole slice exists for: BANKNIFTY is declared `index`, so an empty
     * index reads NO BARS. The futures are reported in the note so the gap is visible, but they are
     * never substituted — swapping the series would change what every fact means, silently.
     */
    public function test_a_declared_index_basis_never_falls_back_to_futures(): void
    {
        config()->set('structure.price_basis.symbols', ['BANKNIFTY' => 'index']);
        $index = $this->seedCanonicalInstrument('BANKNIFTY');
        $future = $this->seedSiblingFuture($index, 'NSE:BANKNIFTY:FUT:20260825');
        $this->seedBars($future->id, 7);

        $c = $this->report->forSymbol('BANKNIFTY');

        $this->assertSame(PriceBasis::Index, $c->basis);
        $this->assertSame(CoverageStatus::NoBars, $c->status, 'declared index with no index bars stays NO BARS');
        $this->assertSame('NSE:BANKNIFTY:INDEX', $c->canonicalKey, 'never the future');
        $this->assertSame(0, $c->m1Rows);
        $this->assertSame('NSE:BANKNIFTY:FUT:20260825', $c->barsFoundOn, 'the unused futures are still surfaced');
        $this->assertStringContainsString('NOT used', $c->toRow()['note']);
    }

    /**
     * BARS ON OTHER INSTRUMENT is reserved for UNDECLARED symbols — where resolution genuinely
     * lands away from the data rather than being told to.
     */
    public function test_an_undeclared_symbol_with_bars_elsewhere_is_a_resolution_defect(): void
    {
        config()->set('structure.price_basis.symbols', []);
        $index = $this->seedCanonicalInstrument('BANKNIFTY');
        $this->seedBars($this->seedSiblingFuture($index, 'NSE:BANKNIFTY:FUT:20260825')->id, 7);

        $c = $this->report->forSymbol('BANKNIFTY');

        $this->assertNull($c->basis);
        $this->assertSame(CoverageStatus::BarsOnOtherInstrument, $c->status);
        $this->assertFalse($c->status->isHealthy());
    }

    /** Resolution is by identity, never by symbol-name prefix. */
    public function test_resolution_does_not_use_symbol_prefix_matching(): void
    {
        // A different underlying whose name starts with the same letters, holding bars.
        $other = $this->seedCanonicalInstrument('NIFTYJUNIOR');
        $this->seedBars($other->id, 9);
        $this->seedCanonicalInstrument('NIFTY');

        $c = $this->report->forSymbol('NIFTY');

        $this->assertSame('NSE:NIFTY:INDEX', $c->canonicalKey);
        $this->assertSame(0, $c->m1Rows, 'NIFTYJUNIOR bars must not be counted for NIFTY');
        $this->assertNull($c->barsFoundOn, 'a different underlying is not a sibling');
    }

    /** The retired store is never counted as coverage. */
    public function test_retired_market_candles_are_not_counted(): void
    {
        $this->seedCanonicalInstrument('NIFTY');

        if (! Schema::hasTable('market_candles')) {
            $this->markTestSkipped('legacy table absent in this schema');
        }

        DB::table('market_candles')->insert([
            'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'granularity' => 'm1',
            'ts' => '2026-08-13 04:00:00', 'source' => 'smartapi_historical',
            'open' => 1, 'high' => 1, 'low' => 1, 'close' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(CoverageStatus::NoBars, $this->report->forSymbol('NIFTY')->status);
        $this->assertSame(0, $this->report->forSymbol('NIFTY')->m1Rows);
    }

    /** No duplicate m1 bars — the composite primary key makes them unrepresentable. */
    public function test_duplicate_bars_are_zero(): void
    {
        $id = $this->seedCanonicalInstrument('NIFTY')->id;
        $this->seedBars($id, 5);

        $this->assertSame(0, $this->report->forSymbol('NIFTY')->duplicates);

        // Re-inserting the same minute must be rejected rather than silently duplicating.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $this->seedBars($id, 1);
    }

    /** Structure and the coverage report resolve the SAME canonical history. */
    public function test_structure_and_the_report_resolve_the_same_history(): void
    {
        $this->seedBars($this->seedCanonicalInstrument('NIFTY')->id, 6);

        $coverage = $this->report->forSymbol('NIFTY');
        $bars = $this->app->make(BarNormalizer::class)->load('NIFTY', 'm1');

        $this->assertSame($coverage->m1Rows, count($bars), 'the report must count what Structure reads');
        $this->assertSame($coverage->earliest, $bars[0]['ts']);
        $this->assertSame($coverage->latest, $bars[count($bars) - 1]['ts']);
    }

    /** Deterministic — the same database yields the same report. */
    public function test_the_report_is_deterministic(): void
    {
        $this->seedBars($this->seedCanonicalInstrument('NIFTY')->id, 4);

        $this->assertEquals($this->report->forSymbol('NIFTY'), $this->report->forSymbol('NIFTY'));
    }

    /** The configured watch set drives the default report. */
    public function test_it_reports_the_configured_watch_set_by_default(): void
    {
        config()->set('marketdata.capture.underlyings', [['name' => 'NIFTY'], ['name' => 'BANKNIFTY']]);
        $this->seedBars($this->seedCanonicalInstrument('NIFTY')->id, 3);
        $this->seedCanonicalInstrument('BANKNIFTY');

        $rows = $this->report->forSymbols();

        $this->assertCount(2, $rows);
        $this->assertSame(CoverageStatus::Resolved, $rows[0]->status);
        $this->assertSame(CoverageStatus::NoBars, $rows[1]->status);
    }

    /** The command fails when an UNDECLARED symbol's history sits somewhere nobody resolves to. */
    public function test_the_command_fails_on_a_resolution_defect(): void
    {
        config()->set('marketdata.capture.underlyings', [['name' => 'BANKNIFTY']]);
        config()->set('structure.price_basis.symbols', []);
        $index = $this->seedCanonicalInstrument('BANKNIFTY');
        $this->seedBars($this->seedSiblingFuture($index, 'NSE:BANKNIFTY:FUT:20260825')->id, 4);

        $this->artisan('market:symbol-coverage')
            ->expectsOutputToContain('do not resolve to the instrument holding their history')
            ->assertFailed();
    }

    /** A declared index basis with missing data is NOT a command failure — it is a data gap. */
    public function test_a_declared_index_without_data_does_not_fail_the_command(): void
    {
        config()->set('marketdata.capture.underlyings', [['name' => 'BANKNIFTY']]);
        config()->set('structure.price_basis.symbols', ['BANKNIFTY' => 'index']);
        $index = $this->seedCanonicalInstrument('BANKNIFTY');
        $this->seedBars($this->seedSiblingFuture($index, 'NSE:BANKNIFTY:FUT:20260825')->id, 4);

        $this->artisan('market:symbol-coverage')->assertSuccessful();
        $this->artisan('market:symbol-coverage', ['--strict' => true])->assertFailed();
    }

    /** Missing DATA alone is reported but does not fail the run unless --strict. */
    public function test_missing_data_only_fails_under_strict(): void
    {
        config()->set('marketdata.capture.underlyings', [['name' => 'BANKNIFTY']]);
        $this->seedCanonicalInstrument('BANKNIFTY');

        $this->artisan('market:symbol-coverage')->assertSuccessful();
        $this->artisan('market:symbol-coverage', ['--strict' => true])->assertFailed();
    }

    /** A dated future under the same underlying as $index. */
    private function seedSiblingFuture(Instrument $index, string $canonicalKey): Instrument
    {
        return Instrument::create([
            'canonical_key' => $canonicalKey,
            'underlying_id' => $index->underlying_id,
            'exchange_segment_id' => $index->exchange_segment_id,
            'kind' => Instrument::KIND_FUTURE,
            'symbol' => $index->symbol,
            'expiry_date' => '2026-08-25',
            'is_active' => true,
        ]);
    }

    private function seedBars(int $instrumentId, int $n): void
    {
        $base = CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC');

        for ($i = 0; $i < $n; $i++) {
            DB::table('instrument_bars')->insert([
                'instrument_id' => $instrumentId, 'granularity' => 'm1',
                'ts_utc' => $base->addMinutes($i)->format('Y-m-d H:i:s'),
                'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100,
                'volume' => 1, 'provider' => 'test', 'grade' => 0, 'revision' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
