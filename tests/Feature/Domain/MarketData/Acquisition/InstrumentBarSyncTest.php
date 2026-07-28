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
            'fact_type' => 'bars', 'granularity' => '1m', 'cadence_seconds' => 60,
            'history_depth_days' => 30, 'provider_precedence' => json_encode(['smartapi']),
            'is_prospective_only' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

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
            'instrument_id' => $this->instrumentId, 'granularity' => '1m', 'ts_utc' => '2026-07-27 03:45:00',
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

    /** Re-running upserts rather than duplicating — the overlap window deliberately re-reads bars. */
    public function test_re_running_corrects_rather_than_duplicates(): void
    {
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 24000, 24010, 23990, 24005, 100]]);
        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        // The same minute comes back with a higher close — a bar that was still forming.
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 24000, 24050, 23990, 24045, 180]]);
        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'));

        $this->assertSame(1, DB::table('instrument_bars')->count());
        $row = DB::table('instrument_bars')->first();
        $this->assertEquals(24045, (float) $row->close);
        $this->assertSame(180, (int) $row->volume);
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

    public function test_dry_run_fetches_but_writes_nothing(): void
    {
        $this->fakeCandles([['2026-07-27T09:15:00+05:30', 24000, 24010, 23990, 24005, 100]]);

        $result = app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-07-27 10:00', 'UTC'), dryRun: true);

        $this->assertSame(1, $result['bars']);
        $this->assertSame(0, DB::table('instrument_bars')->count());
    }
}
