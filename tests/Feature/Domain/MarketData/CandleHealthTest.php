<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Services\CandleHealth;
use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * The monitor reports on the CANONICAL store, over whatever collection currently authorises.
 *
 * Both of those are derived rather than listed: the instrument set comes from active policies and
 * each session key from the instrument's own exchange segment, so onboarding a market is enough to
 * bring it under monitoring.
 */
class CandleHealthTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

    private int $instrumentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instrumentId = $this->seedCollectingNifty();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * NIFTY as a COLLECTING market: canonical index instrument + product + an active bars policy.
     * The policy is what puts it in the report at all — that is the behaviour under test.
     */
    private function seedCollectingNifty(): int
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY');

        $productId = DB::table('products')->insertGetId([
            'exchange_id' => DB::table('exchange_segments')->where('id', $instrument->exchange_segment_id)->value('exchange_id'),
            'exchange_segment_id' => $instrument->exchange_segment_id,
            'underlying_id' => $instrument->underlying_id,
            'code' => 'NIFTY_IDX', 'name' => 'Nifty Index', 'kind' => 'index',
            'quote_currency' => 'INR', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('collection_policies')->insert([
            'scope_type' => 'product', 'scope_id' => $productId, 'fact_type' => 'bars',
            'granularity' => 'm1', 'provider_precedence' => json_encode(['smartapi']),
            'is_active' => true, 'live_enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Instrument::whereKey($instrument->id)->update(['product_id' => $productId]);

        return $instrument->id;
    }

    /** Canonical m1 bars, one per minute from 09:15 IST up to $lastHm. */
    private function seedBars(string $day, string $lastHm): int
    {
        $t = CarbonImmutable::parse("$day 09:15", 'Asia/Kolkata');
        $end = CarbonImmutable::parse("$day $lastHm", 'Asia/Kolkata');
        $n = 0;

        while ($t->lte($end)) {
            DB::table('instrument_bars')->insert([
                'instrument_id' => $this->instrumentId, 'granularity' => 'm1',
                'ts_utc' => $t->utc()->format('Y-m-d H:i:s'),
                'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100,
                'volume' => 0, 'provider' => 'smartapi', 'grade' => 0, 'revision' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $t = $t->addMinute();
            $n++;
        }

        return $n;
    }

    /** owner 23 Nov: the six CoinDCX markets (their own instrument policies) are on the monitor; a dormant one is not. */
    public function test_a_collecting_instrument_policy_appears_with_its_own_utc_day_and_a_dormant_one_does_not(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13 12:00', 'Asia/Kolkata'));  // 06:30 UTC
        $exchange = \App\Domain\MarketData\Identity\Models\Exchange::firstOrCreate(['code' => 'COINDCX'], ['name' => 'CoinDCX', 'timezone' => 'UTC']);
        DB::table('exchanges')->where('id', $exchange->id)->update(['timezone' => 'UTC']);
        $segment = \App\Domain\MarketData\Identity\Models\ExchangeSegment::firstOrCreate(['code' => 'COINDCX_PERP'],
            ['exchange_id' => $exchange->id, 'name' => 'CoinDCX perpetual', 'kind' => 'derivatives']);
        $make = function (string $sym, string $lastUtc, int $minutes) use ($segment) {
            $u = DB::table('underlyings')->insertGetId(['exchange_segment_id' => $segment->id, 'symbol' => $sym, 'asset_class' => 'commodity',
                'created_at' => now(), 'updated_at' => now()]);
            $id = DB::table('instruments')->insertGetId(['canonical_key' => "COINDCX:{$sym}:PERP", 'underlying_id' => $u,
                'exchange_segment_id' => $segment->id, 'kind' => Instrument::KIND_PERPETUAL, 'symbol' => $sym, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('collection_policies')->insert(['scope_type' => 'instrument', 'scope_id' => $id, 'fact_type' => 'bars',
                'granularity' => 'm1', 'provider_precedence' => json_encode(['coindcx']), 'is_active' => true, 'live_enabled' => false,
                'created_at' => now(), 'updated_at' => now()]);
            $t = CarbonImmutable::parse($lastUtc, 'UTC');
            for ($k = $minutes - 1; $k >= 0; $k--) {
                DB::table('instrument_bars')->insert(['instrument_id' => $id, 'granularity' => 'm1',
                    'ts_utc' => $t->subMinutes($k)->format('Y-m-d H:i:s'), 'open' => 1, 'high' => 1, 'low' => 1, 'close' => 1,
                    'volume' => 0, 'provider' => 'coindcx', 'grade' => 0, 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
        };
        $make('XAUUSDT', '2026-07-13 06:29:00', 390);   // every minute of the UTC day so far
        $make('EURUSD', '2026-06-01 10:00:00', 5);      // a dormant experiment: nothing in 7 days

        $rows = collect(app(CandleHealth::class)->snapshot()['rows'])->keyBy('name');

        $this->assertTrue($rows->has('XAUUSDT'));
        $this->assertFalse($rows->has('EURUSD'));
        $this->assertSame('COINDCX_PERP', $rows['XAUUSDT']['session']);
        $this->assertSame(390, $rows['XAUUSDT']['todayBars']);  // counted from 00:00 UTC, not from midnight IST
        $this->assertSame('live', $rows['XAUUSDT']['status']);
    }

    public function test_full_coverage_during_open_session_reads_live_and_healthy(): void
    {
        // Monday 12:00 IST — NSE open (09:15–15:30).
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13 12:00', 'Asia/Kolkata'));
        $seeded = $this->seedBars('2026-07-13', '11:59'); // fresh (1 min old), full coverage so far

        $nifty = collect(app(CandleHealth::class)->snapshot()['rows'])->firstWhere('name', 'NIFTY');

        $this->assertNotNull($nifty, 'a collecting market must appear in the monitor');
        $this->assertTrue($nifty['open']);
        $this->assertSame('live', $nifty['status']);
        $this->assertFalse($nifty['stale']);
        $this->assertFalse($nifty['gappy']);
        $this->assertSame($seeded, $nifty['todayBars']);
        $this->assertSame(1.0, $nifty['coverage']);
    }

    public function test_no_recent_bar_while_open_reads_stale(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13 12:00', 'Asia/Kolkata'));
        // Last bar at 11:00 — 60 min old, well past the stale threshold, while market is open.
        $this->seedBars('2026-07-13', '11:00');

        $snap = app(CandleHealth::class)->snapshot();
        $nifty = collect($snap['rows'])->firstWhere('name', 'NIFTY');

        $this->assertTrue($nifty['stale']);
        $this->assertSame('stale', $nifty['status']);
        $this->assertFalse($snap['healthy']);
    }

    public function test_missing_bars_beyond_tolerance_reads_gap(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13 12:00', 'Asia/Kolkata'));
        // Fresh last bar (11:59) but a big hole earlier: only the last 5 minutes exist.
        $this->seedBars('2026-07-13', '09:15');   // one bar at the open
        $t = CarbonImmutable::parse('2026-07-13 11:55', 'Asia/Kolkata');
        for ($i = 0; $i < 5; $i++) {
            DB::table('instrument_bars')->insert([
                'instrument_id' => $this->instrumentId, 'granularity' => 'm1',
                'ts_utc' => $t->addMinutes($i)->utc()->format('Y-m-d H:i:s'),
                'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100,
                'volume' => 0, 'provider' => 'smartapi', 'grade' => 0, 'revision' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $nifty = collect(app(CandleHealth::class)->snapshot()['rows'])->firstWhere('name', 'NIFTY');

        $this->assertFalse($nifty['stale']);
        $this->assertTrue($nifty['gappy']);
        $this->assertSame('gap', $nifty['status']);
    }

    public function test_expected_elapsed_minutes_is_null_on_weekend(): void
    {
        // 2026-07-11 is a Saturday.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-11 12:00', 'Asia/Kolkata'));
        $this->assertNull(app(MarketSession::class)->expectedElapsedMinutes('nse'));

        $nifty = collect(app(CandleHealth::class)->snapshot()['rows'])->firstWhere('name', 'NIFTY');

        $this->assertNull($nifty['expected']);
        $this->assertNull($nifty['coverage']);
        $this->assertFalse($nifty['stale']); // market closed → never stale
    }

    /** What the Feed Guard reads (market:health-json) for NIFTY: it rings only on stale + open (28 Dec 2026). */
    public function test_the_guard_is_told_nifty_is_stale_only_while_nse_is_open(): void
    {
        $row = function (string $at): array {
            CarbonImmutable::setTestNow(CarbonImmutable::parse($at, 'Asia/Kolkata'));
            $this->app->forgetInstance(MarketSession::class);
            Artisan::call('market:health-json');

            return collect(json_decode(trim(Artisan::output()), true)['candles']['rows'])->firstWhere('key', 'NSE:NIFTY:INDEX');
        };
        $this->seedBars('2026-12-24', '11:00');

        $gap = $row('2026-12-24 11:15');                 // minutes stopped at 11:00 on a trading day
        $this->assertSame(['stale', true], [$gap['status'], $gap['open']]);

        foreach (['2026-12-24 15:45', '2026-12-25 11:15', '2026-12-26 11:15'] as $closed) {  // evening, holiday, Saturday
            $r = $row($closed);
            $this->assertFalse($r['open'], $closed);
            $this->assertNotSame('stale', $r['status'], $closed);
        }
    }

    /** A market with no active policy is not monitored — the list follows collection. */
    public function test_a_non_collecting_market_is_absent_from_the_report(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13 12:00', 'Asia/Kolkata'));
        $this->seedCanonicalInstrument('BANKNIFTY');   // identity only, no policy

        $rows = collect(app(CandleHealth::class)->snapshot()['rows']);

        $this->assertNotNull($rows->firstWhere('name', 'NIFTY'));
        $this->assertNull($rows->firstWhere('name', 'BANKNIFTY'));
    }
}
