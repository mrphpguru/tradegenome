<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Enums\BarGrade;
use App\Domain\MarketData\Acquisition\Services\BarParityVerifier;
use App\Domain\MarketData\Acquisition\Services\BarWriter;
use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Identity\Services\ReasonBIdentityRegistrar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CanonicalBarBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_bar_writer_is_idempotent_on_the_canonical_key(): void
    {
        $instrument = $this->seedIndexInstrument('NIFTY');
        $bars = [
            new Bar(CarbonImmutable::parse('2026-08-04 03:45:00', 'UTC'), 100.0, 101.0, 99.0, 100.5, 10.0, null),
            new Bar(CarbonImmutable::parse('2026-08-04 03:46:00', 'UTC'), 100.5, 102.0, 100.0, 101.5, 12.0, null),
        ];

        $writer = app(BarWriter::class);
        $first = $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary, $bars);
        $second = $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary, $bars);

        $this->assertSame(2, $first->counts->inserted);
        $this->assertSame(0, $second->counts->inserted);
        $this->assertSame(2, $second->counts->updated);
        $this->assertFalse($second->hasConflicts());
        $this->assertSame(2, DB::table('instrument_bars')->count());
    }

    /** Identical observations of one instant are the same fact stated twice — they may collapse. */
    public function test_identical_duplicates_within_one_batch_collapse_without_conflict(): void
    {
        $instrument = $this->seedIndexInstrument('NIFTY');
        $bar = new Bar(CarbonImmutable::parse('2026-08-04 03:45:00', 'UTC'), 100.0, 101.0, 99.0, 100.5, 10.0, null);

        $result = app(BarWriter::class)->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary, [$bar, $bar]);

        $this->assertFalse($result->hasConflicts());
        $this->assertSame(1, DB::table('instrument_bars')->count());
    }

    /** THE HARD INVARIANT: conflicting bars must never silently overwrite one another. */
    public function test_conflicting_bars_in_one_batch_are_refused_and_reported(): void
    {
        $instrument = $this->seedIndexInstrument('CRUDEOIL');
        $ts = CarbonImmutable::parse('2026-07-31 10:29:00', 'UTC');

        $result = app(BarWriter::class)->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary, [
            new Bar($ts, 8038.0, 8049.0, 8035.0, 8035.0, 102.0, null),
            new Bar($ts, 8038.0, 8049.0, 8038.0, 8041.0, 82.0, null),
        ]);

        $this->assertTrue($result->hasConflicts());
        $this->assertSame(0, DB::table('instrument_bars')->count(), 'neither claim may be written');

        $fields = array_map(fn ($c) => $c->field, $result->conflicts);
        $this->assertContains('low', $fields);
        $this->assertContains('close', $fields);
        $this->assertContains('volume', $fields);
    }

    /** Inside the finalization window a changed bar is a CORRECTION — applied, and recorded. */
    public function test_a_forming_bar_may_be_restated_within_the_finalization_window(): void
    {
        $instrument = $this->seedIndexInstrument('NIFTY');
        $ts = CarbonImmutable::parse('2026-08-04 03:45:00', 'UTC');
        $writer = app(BarWriter::class);

        // m1 bar closes 03:46; grace runs to 03:49. Observe at 03:45:30, restate at 03:47.
        $this->travelTo($ts->addSeconds(30));
        $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary,
            [new Bar($ts, 24000.0, 24010.0, 23990.0, 24005.0, 100.0, null)]);

        $this->travelTo($ts->addMinutes(2));
        $result = $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary,
            [new Bar($ts, 24000.0, 24050.0, 23990.0, 24045.0, 180.0, null)]);

        $this->assertFalse($result->hasConflicts());
        $this->assertSame(1, $result->restated);

        $row = DB::table('instrument_bars')->first();
        $this->assertEqualsWithDelta(24045.0, (float) $row->close, 0.0001);
        $this->assertSame(1, (int) $row->revision, 'the correction must be recorded, not silent');
        $this->assertSame('smartapi', $row->provider, 'provider semantics survive a restatement');
        $this->assertSame(BarGrade::ObservedPrimary->value, (int) $row->grade);

        $this->travelBack();
    }

    /** Past the window the bar is a finalized fact and disagreement is a conflict again. */
    public function test_a_finalized_bar_may_not_be_restated(): void
    {
        $instrument = $this->seedIndexInstrument('NIFTY');
        $ts = CarbonImmutable::parse('2026-08-04 03:45:00', 'UTC');
        $writer = app(BarWriter::class);

        $this->travelTo($ts->addSeconds(30));
        $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary,
            [new Bar($ts, 24000.0, 24010.0, 23990.0, 24005.0, 100.0, null)]);

        // 03:45 + 1 min bar + 3 min grace = final at 03:49. Restate at 03:55.
        $this->travelTo($ts->addMinutes(10));
        $result = $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary,
            [new Bar($ts, 24000.0, 24050.0, 23990.0, 24045.0, 180.0, null)]);

        $this->assertTrue($result->hasConflicts());
        $this->assertSame(0, $result->restated);

        $row = DB::table('instrument_bars')->first();
        $this->assertEqualsWithDelta(24005.0, (float) $row->close, 0.0001);
        $this->assertSame(0, (int) $row->revision);

        $this->travelBack();
    }

    /** An identical re-observation is a no-op in the window too — it must not burn a revision. */
    public function test_an_identical_observation_inside_the_window_does_not_increment_revision(): void
    {
        $instrument = $this->seedIndexInstrument('NIFTY');
        $ts = CarbonImmutable::parse('2026-08-04 03:45:00', 'UTC');
        $bar = new Bar($ts, 24000.0, 24010.0, 23990.0, 24005.0, 100.0, null);
        $writer = app(BarWriter::class);

        $this->travelTo($ts->addSeconds(30));
        $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary, [$bar]);
        $result = $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary, [$bar]);

        $this->assertSame(0, $result->restated);
        $this->assertSame(0, (int) DB::table('instrument_bars')->value('revision'));

        $this->travelBack();
    }

    public function test_a_conflicting_bar_never_overwrites_an_already_stored_bar(): void
    {
        $instrument = $this->seedIndexInstrument('GOLD');
        $ts = CarbonImmutable::parse('2026-07-31 10:29:00', 'UTC');
        $writer = app(BarWriter::class);

        $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary,
            [new Bar($ts, 141890.0, 141899.0, 141890.0, 141899.0, 5.0, null)]);

        $second = $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary,
            [new Bar($ts, 141890.0, 141890.0, 141890.0, 141890.0, 1.0, null)]);

        $this->assertTrue($second->hasConflicts());
        $this->assertSame(0, $second->counts->inserted);
        $this->assertSame(0, $second->counts->updated);

        $stored = DB::table('instrument_bars')->first();
        $this->assertEqualsWithDelta(141899.0, (float) $stored->close, 0.0001, 'the stored bar must be untouched');
        $this->assertEqualsWithDelta(5.0, (float) $stored->volume, 0.0001);
    }

    public function test_provider_and_grade_are_stored_independently(): void
    {
        $instrument = $this->seedIndexInstrument('NIFTY');
        $bar = [new Bar(CarbonImmutable::parse('2026-08-04 03:45:00', 'UTC'), 1.0, 1.0, 1.0, 1.0)];

        app(BarWriter::class)->write($instrument, Granularity::M1, 'kotak', BarGrade::Repaired, $bar);

        $row = DB::table('instrument_bars')->first();
        $this->assertSame('kotak', $row->provider);
        $this->assertSame(BarGrade::Repaired->value, (int) $row->grade);
        $this->assertSame(0, (int) $row->revision);
    }

    /** A repaired observation is not "worse" than a derived one — the enum must not imply an order. */
    public function test_grade_distinguishes_observation_from_derivation(): void
    {
        $this->assertTrue(BarGrade::ObservedPrimary->isObserved());
        $this->assertTrue(BarGrade::ObservedSecondary->isObserved());
        $this->assertFalse(BarGrade::Derived->isObserved());
        $this->assertFalse(BarGrade::Repaired->isObserved());
    }

    public function test_ts_utc_is_written_as_utc_wall_clock_not_shifted_by_connection_timezone(): void
    {
        $instrument = $this->seedIndexInstrument('NIFTY');
        $bar = [new Bar(CarbonImmutable::parse('2026-08-04 03:45:00', 'UTC'), 1.0, 1.0, 1.0, 1.0)];

        app(BarWriter::class)->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary, $bar);

        $this->assertSame('2026-08-04 03:45:00',
            CarbonImmutable::parse((string) DB::table('instrument_bars')->value('ts_utc'))->format('Y-m-d H:i:s'));
    }

    public function test_verifier_reports_duplicate_collapse_instead_of_hiding_it(): void
    {
        $instrument = $this->seedIndexInstrument('BANKNIFTY');

        // The same bar under two IST-labelled `ts` values collapsing onto one canonical instant —
        // the legacy double-write this migration has to survive.
        $this->legacyCandle('BANKNIFTY', '2026-08-04 14:13:00', '2026-08-04 08:43:00', 100.0);
        $this->legacyCandle('BANKNIFTY', '2026-08-04 19:43:00', '2026-08-04 08:43:00', 100.0);

        app(BarWriter::class)->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary, [
            new Bar(CarbonImmutable::parse('2026-08-04 08:43:00', 'UTC'), 100.0, 100.0, 100.0, 100.0, 1.0, null),
        ]);

        $r = app(BarParityVerifier::class)->verify('BANKNIFTY', 'nse_idx', 'm1', 'smartapi_historical', '', $instrument->id);

        $this->assertSame(2, $r['legacy_rows']);
        $this->assertSame(1, $r['legacy_instants']);
        $this->assertSame(1, $r['duplicate_rows']);
        $this->assertSame(0, $r['conflicting_instants']);
        $this->assertSame(0, $r['value_mismatches']);
    }

    public function test_verifier_flags_duplicates_that_disagree(): void
    {
        $instrument = $this->seedIndexInstrument('GOLD');

        $this->legacyCandle('GOLD', '2026-08-04 14:13:00', '2026-08-04 08:43:00', 100.0);
        $this->legacyCandle('GOLD', '2026-08-04 19:43:00', '2026-08-04 08:43:00', 142.0);

        app(BarWriter::class)->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary, [
            new Bar(CarbonImmutable::parse('2026-08-04 08:43:00', 'UTC'), 100.0, 100.0, 100.0, 100.0, 1.0, null),
        ]);

        $r = app(BarParityVerifier::class)->verify('GOLD', 'nse_idx', 'm1', 'smartapi_historical', '', $instrument->id);

        $this->assertSame(1, $r['conflicting_instants']);
    }

    /** Identity does not imply collection — Reason B must never switch a series on. */
    public function test_reason_b_registration_creates_identity_but_no_collection_policy(): void
    {
        $this->seedVenue();

        $result = app(ReasonBIdentityRegistrar::class)->register('INDIAVIX', 'index', 'NSE', 'NSE_IDX', 'India VIX');

        $this->assertTrue($result['created']);
        $this->assertSame(Instrument::KIND_INDEX, $result['instrument']->kind);
        $this->assertSame(0, DB::table('collection_policies')->count());
    }

    public function test_reason_b_registration_is_idempotent(): void
    {
        $this->seedVenue();
        $registrar = app(ReasonBIdentityRegistrar::class);

        $first = $registrar->register('INDIAVIX', 'index', 'NSE', 'NSE_IDX', 'India VIX');
        $second = $registrar->register('INDIAVIX', 'index', 'NSE', 'NSE_IDX', 'India VIX');

        $this->assertSame($first['instrument']->id, $second['instrument']->id);
        $this->assertFalse($second['created']);
        $this->assertSame(1, Underlying::query()->where('symbol', 'INDIAVIX')->count());
    }

    private function seedVenue(): ExchangeSegment
    {
        $venue = Exchange::query()->firstOrCreate(
            ['code' => 'NSE'],
            ['name' => 'NSE', 'country' => 'IN', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR', 'market_group' => 'india', 'is_active' => true],
        );

        return ExchangeSegment::query()->firstOrCreate(
            ['exchange_id' => $venue->id, 'code' => 'NSE_IDX'],
            ['name' => 'NSE Index', 'kind' => 'index', 'session_open' => '09:15', 'session_close' => '15:30', 'is_active' => true],
        );
    }

    private function seedIndexInstrument(string $symbol): Instrument
    {
        $segment = $this->seedVenue();
        $asset = Underlying::query()->create([
            'symbol' => $symbol, 'name' => $symbol, 'asset_class' => 'index',
            'exchange_segment_id' => $segment->id, 'is_active' => true,
        ]);

        return Instrument::query()->create([
            'underlying_id' => $asset->id,
            'exchange_segment_id' => $segment->id,
            'kind' => Instrument::KIND_INDEX,
            'symbol' => $symbol,
            'canonical_key' => 'NSE:'.$symbol.':INDEX',
            'display_name' => $symbol,
            'is_active' => true,
        ]);
    }

    private function legacyCandle(string $instrument, string $ts, string $tsUtc, float $price): void
    {
        DB::table('market_candles')->insert([
            'instrument' => $instrument, 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => '', 'ts' => $ts, 'ts_utc' => $tsUtc,
            'open' => $price, 'high' => $price, 'low' => $price, 'close' => $price,
            'volume' => 1, 'oi' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
