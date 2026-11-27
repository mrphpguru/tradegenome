<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\MarketData\Acquisition\Services\InstrumentQuotePoll;
use App\Domain\MarketData\Services\FuturesQuoteHealth;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Slice 01, step 4 — per-expiry futures open interest, depth and circuit band, with simultaneity
 * recorded rather than assumed. See docs/api-work/SLICE-01_PER_EXPIRY_FUTURES.md.
 */
class InstrumentQuotePollTest extends TestCase
{
    use RefreshDatabase;

    private int $productId;

    /** @var array<string, int> canonical key => instrument id */
    private array $instruments = [];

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

        // Front and next month — the pair a rollover comparison needs to be simultaneous.
        $this->instrument('NSE:NIFTY:FUT:2026-07-28', '2026-07-28', 'T1');
        $this->instrument('NSE:NIFTY:FUT:2026-08-25', '2026-08-25', 'T2');

        DB::table('collection_policies')->insert([
            'scope_type' => 'product', 'scope_id' => $this->productId,
            'fact_type' => 'quotes', 'granularity' => null, 'cadence_seconds' => 60,
            'history_depth_days' => null, 'provider_precedence' => json_encode(['smartapi']),
            'is_prospective_only' => true, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function instrument(string $key, string $expiry, string $token): void
    {
        $id = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => $this->productId, 'exchange_segment_id' => 1,
            'kind' => 'future', 'symbol' => 'NIFTY'.$expiry.'FUT', 'canonical_key' => $key,
            'expiry_date' => $expiry, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->instruments[$key] = $id;

        DB::table('instrument_capabilities')->insert([
            ['instrument_id' => $id, 'capability' => 'quotes'],
        ]);
        DB::table('provider_instrument_map')->insert([
            'instrument_id' => $id, 'provider' => 'smartapi', 'provider_token' => $token,
            'provider_symbol' => 'NIFTY'.$expiry.'FUT', 'provider_segment' => 'NFO',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param list<array<string, mixed>> $fetched */
    private function fakeQuotes(array $fetched): void
    {
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response([
                'status' => true, 'data' => ['jwtToken' => 'jwt'],
            ], 200),
            'https://smartapi.test/rest/secure/angelbroking/market/v1/quote/' => Http::response([
                'status' => true, 'data' => ['fetched' => $fetched],
            ], 200),
        ]);
    }

    private function bothContracts(): void
    {
        $this->fakeQuotes([
            ['exchange' => 'NFO', 'symbolToken' => 'T1', 'tradingSymbol' => 'NIFTY28JUL26FUT',
                'ltp' => 23983.2, 'opnInterest' => 6120790, 'tradeVolume' => 1000,
                'lowerCircuit' => 21625.2, 'upperCircuit' => 26430.8,
                'depth' => ['buy' => [['price' => 23983, 'quantity' => 75, 'orders' => 2]], 'sell' => [['price' => 23984, 'quantity' => 150, 'orders' => 3]]]],
            ['exchange' => 'NFO', 'symbolToken' => 'T2', 'tradingSymbol' => 'NIFTY25AUG26FUT',
                'ltp' => 24120.1, 'opnInterest' => 13653445, 'tradeVolume' => 500],
        ]);
    }

    public function test_it_persists_open_interest_depth_and_circuit_band(): void
    {
        $this->bothContracts();

        app(InstrumentQuotePoll::class)->poll(CarbonImmutable::parse('2026-07-28 10:11:30', 'UTC'));

        $front = DB::table('instrument_quotes')->where('instrument_id', $this->instruments['NSE:NIFTY:FUT:2026-07-28'])->first();

        // Open interest is the fact this stream exists for — the candle API carries none.
        $this->assertSame(6120790, (int) $front->open_interest);
        $this->assertEquals(21625.2, (float) $front->lower_circuit);
        $this->assertEquals(26430.8, (float) $front->upper_circuit);
        $this->assertNotNull($front->depth);
        $this->assertSame(23983, json_decode($front->depth, true)['buy'][0]['price']);
    }

    /**
     * Rollover is OI(next)/OI(front). The comparison is only sound if both were observed together,
     * so both rows must share ONE observation and the SAME instant.
     */
    public function test_the_batch_shares_one_observation_and_one_instant(): void
    {
        $this->bothContracts();

        app(InstrumentQuotePoll::class)->poll(CarbonImmutable::parse('2026-07-28 10:11:30', 'UTC'));

        $rows = DB::table('instrument_quotes')->get();
        $this->assertCount(2, $rows);
        $this->assertCount(1, $rows->pluck('observation_id')->unique(), 'both contracts share one observation');
        $this->assertCount(1, $rows->pluck('ts_utc')->unique(), 'both contracts share one instant');

        // Truncated to the cycle minute, not each row's arrival time.
        $this->assertSame('2026-07-28 10:11:00', $rows->first()->ts_utc);

        $observation = DB::table('observations')->first();
        $this->assertSame('ok', $observation->status);
        $this->assertSame(2, (int) $observation->expected_members);
        $this->assertSame(2, (int) $observation->observed_members);
    }

    /** A batch that returns fewer legs than requested is `partial` — leg-level honesty. */
    public function test_a_short_batch_is_recorded_as_partial(): void
    {
        $this->fakeQuotes([
            ['exchange' => 'NFO', 'symbolToken' => 'T1', 'tradingSymbol' => 'NIFTY28JUL26FUT',
                'ltp' => 23983.2, 'opnInterest' => 6120790],
        ]);

        app(InstrumentQuotePoll::class)->poll(CarbonImmutable::parse('2026-07-28 10:11:00', 'UTC'));

        $observation = DB::table('observations')->first();
        $this->assertSame('partial', $observation->status);
        $this->assertSame(2, (int) $observation->expected_members);
        $this->assertSame(1, (int) $observation->observed_members);

        // The leg that did not come back is absent, not written as a zero.
        $this->assertSame(1, DB::table('instrument_quotes')->count());
    }

    /** One exchange call per batch, not one per product — and never one per instrument. */
    public function test_the_whole_watch_set_is_quoted_in_a_single_call(): void
    {
        $this->bothContracts();

        app(InstrumentQuotePoll::class)->poll(CarbonImmutable::parse('2026-07-28 10:11:00', 'UTC'));

        $calls = Http::recorded(fn ($request) => str_contains($request->url(), '/market/v1/quote/'))->count();
        $this->assertSame(1, $calls);
        $this->assertSame(1, DB::table('observations')->count());
    }

    public function test_an_instrument_that_does_not_declare_quotes_is_skipped(): void
    {
        DB::table('instrument_capabilities')
            ->where('instrument_id', $this->instruments['NSE:NIFTY:FUT:2026-08-25'])->delete();
        $this->bothContracts();

        $result = app(InstrumentQuotePoll::class)->poll(CarbonImmutable::parse('2026-07-28 10:11:00', 'UTC'));

        $this->assertSame(1, $result['skipped']);
        $this->assertSame(1, $result['instruments']);
    }

    public function test_re_polling_the_same_minute_corrects_rather_than_duplicates(): void
    {
        $this->bothContracts();
        $at = CarbonImmutable::parse('2026-07-28 10:11:00', 'UTC');

        app(InstrumentQuotePoll::class)->poll($at);
        app(InstrumentQuotePoll::class)->poll($at);

        $this->assertSame(2, DB::table('instrument_quotes')->count());
    }

    public function test_dry_run_fetches_but_writes_nothing(): void
    {
        $this->bothContracts();

        $result = app(InstrumentQuotePoll::class)->poll(CarbonImmutable::parse('2026-07-28 10:11:00', 'UTC'), dryRun: true);

        $this->assertSame(2, $result['quotes']);
        $this->assertSame(0, DB::table('instrument_quotes')->count());
        $this->assertSame(0, DB::table('observations')->count());
    }

    public function test_a_contract_past_its_expiry_is_not_quoted_but_expiry_day_is(): void
    {
        $this->bothContracts();

        // 26 Aug: the July contract has expired, the August one is still live (and quoted on its expiry day, 25 Aug)
        app(InstrumentQuotePoll::class)->poll(CarbonImmutable::parse('2026-08-25 05:00:00', 'UTC'));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/market/v1/quote/') && $r['exchangeTokens']['NFO'] === ['T2']);
        $this->assertSame([$this->instruments['NSE:NIFTY:FUT:2026-08-25']], DB::table('instrument_quotes')->pluck('instrument_id')->all());
    }

    public function test_health_names_stale_quotes_the_last_refusal_and_a_front_month_not_collected(): void
    {
        $now = CarbonImmutable::parse('2026-07-28 05:00:00', 'UTC');  // Tuesday 10:30 IST, NSE open
        DB::table('exchange_segments')->updateOrInsert(['id' => 1], ['exchange_id' => 1, 'code' => 'NSE_FO', 'name' => 'NSE F&O',
            'kind' => 'futures', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->bothContracts();
        app(InstrumentQuotePoll::class)->poll(CarbonImmutable::parse('2026-07-28 04:50:00', 'UTC'));
        Cache::put(InstrumentQuotePoll::LAST_ERROR,
            ['at' => '2026-07-28T04:59:00Z', 'provider' => 'smartapi', 'error' => 'Tokens max limit exceeded [AB4029]'], 600);
        // a nearer contract that the broker gave no token: the front month is not collected
        $front = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => $this->productId, 'exchange_segment_id' => 1, 'kind' => 'future',
            'symbol' => 'NIFTY-W', 'canonical_key' => 'NSE:NIFTY:FUT:2026-07-28W', 'expiry_date' => '2026-07-28', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('instruments')->where('canonical_key', 'NSE:NIFTY:FUT:2026-07-28')->update(['expiry_date' => '2026-07-29']);

        $h = app(FuturesQuoteHealth::class)->snapshot($now);

        $this->assertSame([['session' => 'nse', 'open' => true, 'status' => 'stale', 'age' => 10, 'have' => 2, 'expected' => 2]], $h['sessions']);
        $this->assertSame('Tokens max limit exceeded [AB4029]', $h['last_error']['error']);
        $this->assertSame([['contract' => 'NSE:NIFTY:FUT:2026-07-28W', 'expiry' => '2026-07-28', 'why' => 'no SmartAPI token mapped']], $h['missing']);
        $this->assertNotNull($front);
    }
}
