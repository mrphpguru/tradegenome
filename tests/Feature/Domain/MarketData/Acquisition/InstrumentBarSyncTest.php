<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\MarketData\Acquisition\Services\InstrumentBarSync;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Slice 01, step 3 — the acquisition path is driven by COLLECTION POLICY, resolves provider tokens
 * through the mapping table, and writes true UTC. See docs/api-work/SLICE-01_PER_EXPIRY_FUTURES.md.
 */
class InstrumentBarSyncTest extends TestCase
{
    use RefreshDatabase;

    private int $instrumentId;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['brokerfeed.smartapi' => array_merge((array) config('brokerfeed.smartapi'), [
            'base' => 'https://smartapi.test', 'totp_secret' => 'JBSWY3DPEHPK3PXP',
        ])]);

        $this->productId = DB::table('products')->insertGetId([
            'exchange_id' => 1, 'underlying_id' => 1, 'exchange_segment_id' => 1,
            'code' => 'NIFTY_FUT', 'name' => 'NIFTY Futures', 'kind' => 'future',
            'quote_currency' => 'INR', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->instrumentId = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => $this->productId, 'exchange_segment_id' => 1,
            'kind' => 'future', 'symbol' => 'NIFTY28JUL26FUT',
            'canonical_key' => 'NSE:NIFTY:FUT:2026-07-28', 'expiry_date' => '2026-07-28',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('instrument_capabilities')->insert([
            ['instrument_id' => $this->instrumentId, 'capability' => 'bars'],
        ]);

        DB::table('provider_instrument_map')->insert([
            'instrument_id' => $this->instrumentId, 'provider' => 'smartapi',
            'provider_token' => 'T1', 'provider_symbol' => 'NIFTY28JUL26FUT', 'provider_segment' => 'NFO',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->policy();
    }

    private function policy(string $scopeType = 'product', ?int $scopeId = null): void
    {
        DB::table('collection_policies')->insert([
            'scope_type' => $scopeType, 'scope_id' => $scopeId ?? $this->productId,
            'fact_type' => 'bars', 'granularity' => 'm1', 'cadence_seconds' => 60,
            'history_depth_days' => 30, 'provider_precedence' => json_encode(['smartapi']),
            'is_prospective_only' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The live watermark must be read in the STORED vocabulary, or every run cold-starts. */
    public function test_a_second_sync_resumes_from_the_watermark_instead_of_cold_starting(): void
    {
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 24000, 24010, 23990, 24005, 100]]);
        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response(
                ['status' => true, 'data' => ['jwtToken' => 'jwt']], 200),
            'https://smartapi.test/rest/secure/angelbroking/historical/v1/getCandleData' => function ($request) {
                $this->lastFrom = $request->data()['fromdate'] ?? null;

                return Http::response(['status' => true, 'data' => []], 200);
            },
        ]);

        // A minute later, not the same instant: the policy's 60s cadence now gates the sweep, and
        // two runs at one identical timestamp is something only a test ever did.
        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:01', 'UTC'));

        // 03:45 UTC is the bar we stored; the second run must start ~there, not 5 days earlier.
        $this->assertNotNull($this->lastFrom);
        $this->assertStringStartsWith('2026-07-27', (string) $this->lastFrom,
            'the watermark was ignored and the sync cold-started again');
    }

    /** Backfill walks BACKWARDS from the oldest stored bar until history_depth_days is reached. */
    public function test_backfill_only_runs_for_policies_that_asked_for_history(): void
    {
        DB::table('collection_policies')->update(['backfill_enabled' => false]);
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 24000, 24010, 23990, 24005, 100]]);

        $result = app(InstrumentBarSync::class)->backfill(maxChunks: 1);

        $this->assertSame(0, $result['instruments'], 'no policy asked for history');
    }

    /** Dated futures cannot be backfilled — a contract that never traded has no past to fetch. */
    public function test_backfill_skips_dated_futures(): void
    {
        DB::table('collection_policies')->update(['backfill_enabled' => true, 'history_depth_days' => 365]);
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 24000, 24010, 23990, 24005, 100]]);

        $result = app(InstrumentBarSync::class)->backfill(maxChunks: 1);

        $this->assertSame(0, $result['instruments'], 'the only instrument here is a dated future');
    }

    private ?string $lastFrom = null;

    /** @var list<array<int, mixed>> the candle payload the faked endpoint currently returns */
    private array $candles = [];

    /**
     * Registered ONCE, reading a mutable property. Http::fake() keeps the FIRST matching stub for a
     * URL, so re-calling it with a new payload is silently ignored — which is exactly what made the
     * re-run test appear to prove the upsert was broken when it was not.
     *
     * @param  list<array{0:string,1:float,2:float,3:float,4:float,5:int|string}>  $candles
     */
    private function fakeCandles(array $candles): void
    {
        $this->candles = $candles;

        if (Http::recorded()->isNotEmpty() || $this->fakeRegistered) {
            return;
        }
        $this->fakeRegistered = true;

        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response([
                'status' => true, 'data' => ['jwtToken' => 'jwt'],
            ], 200),
            'https://smartapi.test/rest/secure/angelbroking/historical/v1/getCandleData' => fn () => Http::response([
                'status' => true, 'data' => $this->candles,
            ], 200),
        ]);
    }

    private bool $fakeRegistered = false;

    public function test_it_converts_provider_local_time_to_true_utc(): void
    {
        // SmartAPI returns ISO timestamps carrying +05:30. 09:15 IST is 03:45 UTC — the NSE open.
        // Relabelling instead of converting is exactly what made bars and chain captures unjoinable.
        $this->fakeCandles([
            ['2026-07-27T09:15:00+05:30', 24000, 24010, 23990, 24005, 100],
            ['2026-07-27T09:16:00+05:30', 24005, 24020, 24000, 24015, 120],
        ]);

        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        $this->assertDatabaseHas('instrument_bars', [
            // The policy and the fact store now use ONE spelling, so this asserts the same token
            // the policy carries. It did not always: the two enums spelled granularity in opposite
            // orders, and writing the policy's value here put two spellings of one timeframe in
            // the column. Guarded now by GranularityVocabularyTest.
            'instrument_id' => $this->instrumentId, 'granularity' => 'm1', 'ts_utc' => '2026-07-27 03:45:00',
        ]);
        $this->assertDatabaseMissing('instrument_bars', ['ts_utc' => '2026-07-27 09:15:00']);
    }

    /** A negative volume is impossible in a real market — reject it without losing the bar. */
    public function test_implausible_volume_is_rejected_to_null_without_failing_the_batch(): void
    {
        $this->fakeCandles([
            ['2026-07-27T09:15:00+05:30', 24000, 24010, 23990, 24005, 100],
            ['2026-07-27T09:16:00+05:30', 24005, 24020, 24000, 24015, -38],   // provider garbage
            ['2026-07-27T09:17:00+05:30', 24015, 24030, 24010, 24025, 140],
        ]);

        $result = app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        $this->assertSame(0, $result['failed'], 'one bad value must not fail the whole batch');
        $this->assertSame(3, $result['bars'], 'the surrounding good bars are still written');

        // null means "unknown", which is true. 0 would mean "no contracts traded", which is not.
        $this->assertNull(DB::table('instrument_bars')->where('ts_utc', '2026-07-27 03:46:00')->value('volume'));
        $this->assertSame(100, (int) DB::table('instrument_bars')->where('ts_utc', '2026-07-27 03:45:00')->value('volume'));
    }

    /** Capability is checked, not assumed — an instrument without `bars` is skipped, not special-cased. */
    public function test_an_instrument_that_does_not_declare_bars_is_skipped(): void
    {
        DB::table('instrument_capabilities')->where('instrument_id', $this->instrumentId)->delete();
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 1, 1, 1, 1, 1]]);

        $result = app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, $result['instruments']);
        $this->assertSame(0, DB::table('instrument_bars')->count());
    }

    /** No provider mapping means no provider can serve it — absence, not an error. */
    public function test_an_instrument_with_no_provider_mapping_yields_nothing(): void
    {
        DB::table('provider_instrument_map')->where('instrument_id', $this->instrumentId)->delete();
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 1, 1, 1, 1, 1]]);

        $result = app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        $this->assertSame(0, $result['failed']);
        $this->assertSame(0, DB::table('instrument_bars')->count());
    }

    /** Re-running an IDENTICAL bar is idempotent — the overlap window re-reads bars every cycle. */
    public function test_re_running_identical_bars_is_idempotent(): void
    {
        $bar = [['2026-07-27T09:15:00+05:30', 24000, 24010, 23990, 24005, 100]];
        $this->fakeCandles($bar);
        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));
        $this->fakeCandles($bar);
        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        $this->assertSame(1, DB::table('instrument_bars')->count());
        $this->assertEquals(24005, (float) DB::table('instrument_bars')->value('close'));
    }

    /**
     * A re-fetch that DISAGREES is refused, not applied.
     *
     * This service previously upserted, so a restated bar silently replaced the stored one and no
     * record survived that the two ever differed — last-write-wins dressed up as "correcting a
     * forming bar". It cannot distinguish a genuine restatement from a provider regression.
     *
     * KNOWN CONSEQUENCE: a bar first seen while still forming now stays partial, because its later
     * complete version conflicts. Fixing that needs a bounded restatement rule written to
     * `revision` (a recorded correction, not a silent one) — an approved rule, not a storage
     * default. Until then the store prefers a stale-but-attested bar over an unattributable one.
     */
    public function test_a_conflicting_re_fetch_is_refused_and_the_stored_bar_survives(): void
    {
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 24000, 24010, 23990, 24005, 100]]);
        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 24000, 24050, 23990, 24045, 180]]);
        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        $this->assertSame(1, DB::table('instrument_bars')->count());
        $row = DB::table('instrument_bars')->first();
        $this->assertEquals(24005, (float) $row->close, 'the attested bar must not be overwritten');
        $this->assertSame(100, (int) $row->volume);
    }

    /** Policy drives selection: an instrument outside the policy's scope is not synced. */
    public function test_only_instruments_in_policy_scope_are_synced(): void
    {
        DB::table('collection_policies')->update(['scope_id' => $this->productId + 99]);
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 1, 1, 1, 1, 1]]);

        $result = app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        $this->assertSame(0, $result['instruments']);
        $this->assertSame(0, DB::table('instrument_bars')->count());
    }

    public function test_a_continuous_series_in_the_product_is_never_asked_of_a_broker(): void
    {
        // 27 Nov 2026: MCX:CRUDEOIL:CONT / NATURALGAS:CONT were asked for every 2 minutes ("No provider could serve")
        $cont = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => $this->productId, 'exchange_segment_id' => 1,
            'kind' => 'continuous_future', 'symbol' => 'NIFTY-CONT', 'canonical_key' => 'NSE:NIFTY:CONT',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('instrument_capabilities')->insert(['instrument_id' => $cont, 'capability' => 'bars']);
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 1, 1, 1, 1, 1]]);

        $result = app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        $this->assertSame(1, $result['instruments']);
        $this->assertSame(0, DB::table('instrument_bars')->where('instrument_id', $cont)->count());
    }

    public function test_the_live_sync_skips_contracts_that_expired_before_yesterday(): void
    {
        // 24 Nov 2026: expired Aug/Sep/Oct MCX contracts were asked for every 2 minutes
        $this->fakeCandles([['2026-07-30T09:15:00+05:30', 1, 1, 1, 1, 1]]);
        $sync = app(InstrumentBarSync::class);

        $this->assertSame(1, $sync->sync(CarbonImmutable::parse('2026-07-29 05:00', 'UTC'), true, true)['instruments']);   // expired yesterday: one more day
        $this->assertSame(0, $sync->sync(CarbonImmutable::parse('2026-07-30 05:00', 'UTC'), true, true)['instruments']);   // two days after: skipped
    }

    public function test_nothing_is_asked_while_the_market_is_closed_except_10_minutes_after_the_close(): void
    {
        // 24 Nov 2026: ~2,800 SmartAPI requests an hour for a closed market (a holiday morning)
        DB::table('exchanges')->updateOrInsert(['id' => 1], ['code' => 'NSE', 'name' => 'NSE', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('exchange_segments')->updateOrInsert(['id' => 1], ['exchange_id' => 1, 'code' => 'NSE_FO', 'name' => 'NSE F&O',
            'kind' => 'futures', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('instruments')->where('id', $this->instrumentId)->update(['expiry_date' => '2026-08-27']);
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 1, 1, 1, 1, 1]]);
        $sync = app(InstrumentBarSync::class);
        $at = fn (string $t) => CarbonImmutable::parse($t, 'Asia/Kolkata')->utc();

        $this->assertSame(1, $sync->sync($at('2026-07-27 11:00'), true, true)['instruments']);   // open
        $this->assertSame(1, $sync->sync($at('2026-07-27 15:38'), true, true)['instruments']);   // 8 min after the close
        $this->assertSame(1, $sync->sync($at('2026-07-27 15:50'), true, true)['closed']);        // closed
        $this->assertSame(1, $sync->sync($at('2026-07-27 08:30'), true, true)['closed']);        // before the open
        $this->assertSame(1, $sync->sync($at('2026-07-25 11:00'), true, true)['closed']);        // Saturday
        config(['market_holidays.days' => ['2026-07-28' => ['name' => 'test holiday', 'nse' => 'closed', 'mcx' => 'closed']]]);
        $this->assertSame(1, $sync->sync($at('2026-07-28 11:00'), true, true)['closed']);        // exchange holiday
    }

    public function test_dry_run_fetches_but_writes_nothing(): void
    {
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 24000, 24010, 23990, 24005, 100]]);

        $result = app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'), dryRun: true);

        $this->assertSame(1, $result['bars']);
        $this->assertSame(0, DB::table('instrument_bars')->count());
    }
}
