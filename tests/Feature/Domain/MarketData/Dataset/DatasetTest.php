<?php

namespace Tests\Feature\Domain\MarketData\Dataset;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Dataset\DaySettler;
use App\Domain\MarketData\Dataset\FeedReconciler;
use App\Domain\MarketData\Dataset\ResearchSeries;
use App\Domain\MarketData\Dataset\SourceEquivalence;
use App\Domain\MarketData\Dataset\SpareTrimmer;
use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Doc 18 · three sources, one truth: settle, reconcile, equivalence, research series, spare trimming. */
class DatasetTest extends TestCase
{
    use RefreshDatabase;

    private int $gold;

    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.dataset.equivalence_sessions' => 2, 'marketdata.dataset.equivalence_min_compared' => 1,
            'marketdata.capture.session_providers' => ['nifty' => 'kotak'],
            'marketdata.capture.underlyings' => [['name' => 'NIFTY', 'session' => 'nifty']]]);
        $product = DB::table('products')->insertGetId(['exchange_id' => 1, 'underlying_id' => 1, 'exchange_segment_id' => 1,
            'code' => 'GOLD_FUT', 'name' => 'Gold', 'kind' => 'future', 'quote_currency' => 'INR', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now()]);
        $this->gold = DB::table('instruments')->insertGetId(['underlying_id' => 1, 'product_id' => $product, 'exchange_segment_id' => 1,
            'kind' => 'future', 'symbol' => 'GOLDFEB', 'canonical_key' => 'MCX:GOLD:FUT:20270205', 'expiry_date' => '2027-02-05',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('collection_policies')->insert(['scope_type' => 'product', 'scope_id' => $product, 'fact_type' => 'bars',
            'granularity' => 'm1', 'cadence_seconds' => 60, 'provider_precedence' => json_encode(['smartapi']),
            'is_prospective_only' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function bar(string $provider, string $ts, float $close, float $volume = 10): void
    {
        DB::table('instrument_bars_raw')->insert(['instrument_id' => $this->gold, 'granularity' => 'm1', 'provider' => $provider,
            'ts_utc' => $ts, 'open' => 100, 'high' => 101, 'low' => 99, 'close' => $close, 'volume' => $volume]);
    }

    /** 27 Nov: two brokers, one identical minute, one differing, one only Fyers has. */
    private function day(string $date, bool $differ = true): void
    {
        $this->bar('smartapi', "{$date} 04:00:00", 100.5);
        $this->bar('fyers', "{$date} 04:00:00", 100.5);
        $this->bar('smartapi', "{$date} 04:01:00", 100.5);
        $this->bar('fyers', "{$date} 04:01:00", $differ ? 100.75 : 100.5);
        $this->bar('fyers', "{$date} 04:02:00", 100.5);
        // a no-trade minute: Fyers sends a flat zero-volume bar, SmartAPI nothing — neither is missing data
        DB::table('instrument_bars_raw')->insert(['instrument_id' => $this->gold, 'granularity' => 'm1', 'provider' => 'fyers',
            'ts_utc' => "{$date} 04:03:00", 'open' => 100.5, 'high' => 100.5, 'low' => 100.5, 'close' => 100.5, 'volume' => 0]);
    }

    public function test_settle_stores_each_brokers_own_day_side_by_side(): void
    {
        $fake = fn (string $p, float $close) => new class($p, $close) implements CandleAcquisition
        {
            public function __construct(private string $p, private float $c) {}

            public function provider(): string
            {
                return $this->p;
            }

            public function supports(Instrument $instrument, Granularity $granularity): bool
            {
                return true;
            }

            public function fetch(Instrument $instrument, Granularity $granularity, TimeWindow $window): array
            {
                return [new Bar(CarbonImmutable::parse('2026-11-27 04:00', 'UTC'), 1, 2, 0.5, $this->c, 7)];
            }
        };
        $this->app->instance(CandleAcquisitionRegistry::class, new CandleAcquisitionRegistry([$fake('smartapi', 1.5), $fake('fyers', 1.75)]));

        $out = app(DaySettler::class)->settle(CarbonImmutable::parse('2026-11-27 12:00', 'Asia/Kolkata'));

        $this->assertSame(1, $out['smartapi']['bars']);
        $this->assertEquals([1.5, 1.75], DB::table('instrument_bars_raw')->orderBy('provider', 'desc')->pluck('close')->map('floatval')->all());
    }

    public function test_reconcile_counts_completeness_and_identical_values_per_broker(): void
    {
        $this->day('2026-11-27');

        app(FeedReconciler::class)->reconcile(CarbonImmutable::parse('2026-11-27 12:00', 'Asia/Kolkata'));

        $fy = DB::table('feed_reconciliation')->where('provider', 'fyers')->first();
        $this->assertSame(['MCX', 'smartapi', 3, 3, 2], [$fy->market, $fy->primary_provider, (int) $fy->expected, (int) $fy->have, (int) $fy->compared]);
        $id = json_decode($fy->identical, true);
        $this->assertSame(2, $id['n']);
        $this->assertSame(1, $id['close']);
        $this->assertSame(2, $id['open']);
        $sa = DB::table('feed_reconciliation')->where('provider', 'smartapi')->first();
        $this->assertSame(2, (int) $sa->have, 'the primary is short one minute that only Fyers has');
    }

    public function test_a_broker_is_proven_only_after_identical_sessions_and_one_difference_unproves_it(): void
    {
        $eq = app(SourceEquivalence::class);
        $this->day('2026-11-25', differ: false);
        app(FeedReconciler::class)->reconcile(CarbonImmutable::parse('2026-11-25 12:00', 'Asia/Kolkata'));
        $this->assertFalse($eq->proven('bars', 'MCX', 'fyers'), 'one session of two');
        $this->day('2026-11-26', differ: false);
        app(FeedReconciler::class)->reconcile(CarbonImmutable::parse('2026-11-26 12:00', 'Asia/Kolkata'));
        $this->assertTrue($eq->proven('bars', 'MCX', 'fyers'));
        $this->day('2026-11-27');
        app(FeedReconciler::class)->reconcile(CarbonImmutable::parse('2026-11-27 12:00', 'Asia/Kolkata'));
        $status = $eq->status('bars', 'MCX', 'fyers');
        $this->assertFalse($status['proven']);
        $this->assertStringContainsString('close differs on 1 of 2', $status['why']);
    }

    public function test_the_research_series_never_mixes_an_unproven_broker_in(): void
    {
        $this->day('2026-11-27');
        $series = app(ResearchSeries::class);
        $from = CarbonImmutable::parse('2026-11-27 04:00', 'UTC');
        $to = CarbonImmutable::parse('2026-11-27 04:05', 'UTC');

        $r = $series->bars($this->gold, $from, $to);
        $this->assertSame(['smartapi' => 2], $r['sources']);
        $this->assertSame(['2026-11-27 04:02:00'], $r['holes']);
        $this->assertSame('ds-1', $r['rule']);

        DB::table('feed_reconciliation')->insert(['trade_date' => '2026-11-26', 'data_type' => 'bars', 'scope' => 'x', 'market' => 'MCX',
            'provider' => 'fyers', 'primary_provider' => 'smartapi', 'expected' => 5, 'have' => 5, 'compared' => 5,
            'identical' => json_encode(['n' => 5, 'close' => 5]), 'rule_version' => 'ds-1']);
        DB::table('feed_reconciliation')->insert(['trade_date' => '2026-11-25', 'data_type' => 'bars', 'scope' => 'x', 'market' => 'MCX',
            'provider' => 'fyers', 'primary_provider' => 'smartapi', 'expected' => 5, 'have' => 5, 'compared' => 5,
            'identical' => json_encode(['n' => 5, 'close' => 5]), 'rule_version' => 'ds-1']);
        $r = $series->bars($this->gold, $from, $to);
        $this->assertSame(['smartapi' => 2, 'fyers' => 1], $r['sources'], 'proven: the missing minute is filled, marked fyers');
        $this->assertSame([], $r['holes']);
    }

    private function capture(string $source, string $at, float $ceLtp = 10, bool $spare = false): int
    {
        $t = $spare ? 'option_chain_spare_' : 'option_chain_';
        $id = DB::table($t.'captures')->insertGetId(['underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => '2026-12-01',
            'captured_at' => $at, 'leg_count' => 2, 'status' => 'ok', 'source' => $source, 'created_at' => now(), 'updated_at' => now()]);
        DB::table($t.'strikes')->insert(['capture_id' => $id, 'strike' => 25700, 'ce_ltp' => $ceLtp, 'ce_oi' => 100, 'pe_ltp' => 12, 'pe_oi' => 90]);

        return $id;
    }

    public function test_a_chain_minute_is_one_whole_capture_from_the_primary_or_nothing(): void
    {
        $k = $this->capture('kotak', '2026-11-27 04:00:00');
        $this->capture('fyers', '2026-11-27 04:00:00', 10.05, spare: true);
        $this->capture('fyers', '2026-11-27 04:01:00');   // a failover board: the only board of that minute
        $series = app(ResearchSeries::class);

        $a = $series->chainAt('NIFTY', '2026-12-01', CarbonImmutable::parse('2026-11-27 04:00:20', 'UTC'));
        $this->assertSame([$k, 'kotak'], [$a['capture_id'], $a['source']]);
        $this->assertEquals(10, $a['strikes'][0]->ce_ltp);
        $b = $series->chainAt('NIFTY', '2026-12-01', CarbonImmutable::parse('2026-11-27 04:01', 'UTC'));
        $this->assertNull($b['source'], 'Fyers is not proven for NSE chains: not testable, never guessed');

        app(FeedReconciler::class)->reconcile(CarbonImmutable::parse('2026-11-27 12:00', 'Asia/Kolkata'));
        $row = DB::table('feed_reconciliation')->where('data_type', 'chains')->where('provider', 'fyers')->first();
        $this->assertSame(1, (int) $row->compared);
        $this->assertSame(['n' => 1, 'ce_ltp' => 0, 'ce_oi' => 1], array_intersect_key(json_decode($row->identical, true), ['n' => 1, 'ce_ltp' => 1, 'ce_oi' => 1]));
        $this->assertSame([['date' => '2026-11-27', 'primary' => 1, 'stand_in' => 0, 'missing' => 1, 'primary_source' => 'kotak']],
            $series->chainCoverage('NIFTY', '2026-12-01', CarbonImmutable::parse('2026-11-27 00:00', 'UTC'), CarbonImmutable::parse('2026-11-27 23:00', 'UTC')));
    }

    public function test_trim_removes_only_old_spares_the_primary_also_has(): void
    {
        $this->capture('kotak', '2026-10-01 04:05:00');
        $gone = $this->capture('fyers', '2026-10-01 04:05:00', spare: true);
        $this->capture('kotak', '2026-10-01 04:00:00');
        $sample = $this->capture('fyers', '2026-10-01 04:00:00', spare: true);
        $standIn = $this->capture('fyers', '2026-10-01 04:06:00', spare: true);
        $this->capture('kotak', '2026-11-20 04:05:00');
        $recent = $this->capture('fyers', '2026-11-20 04:05:00', spare: true);
        $now = CarbonImmutable::parse('2026-11-27 12:00', 'UTC');

        $dry = app(SpareTrimmer::class)->trim($now, dry: true);
        $this->assertSame(1, $dry['chain_captures']);
        $this->assertSame(4, DB::table('option_chain_spare_captures')->count(), 'dry run deletes nothing');

        app(SpareTrimmer::class)->trim($now);
        $left = DB::table('option_chain_spare_captures')->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$sample, $standIn, $recent], $left);
        $this->assertSame(0, DB::table('option_chain_spare_strikes')->where('capture_id', $gone)->count());
        $this->assertSame(3, DB::table('option_chain_captures')->where('source', 'kotak')->count(), 'the primary is never touched');
    }

    private function canonical(string $provider, string $ts, float $close, ?int $oi = null): void
    {
        DB::table('instrument_bars')->insert(['instrument_id' => $this->gold, 'granularity' => 'm1', 'ts_utc' => $ts,
            'open' => 100, 'high' => 101, 'low' => 99, 'close' => $close, 'volume' => 10, 'open_interest' => $oi,
            'provider' => $provider, 'grade' => 0, 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Owner 4 Dec 2026 (doc 18 D1, doc 103 §4b): the settle replaces a live Fyers minute with SmartAPI's settled copy. */
    public function test_promote_replaces_fallback_minutes_with_the_primarys_settled_copy_and_nothing_else(): void
    {
        $this->day('2026-11-27');                                   // raw: smartapi 04:00 + 04:01, fyers 04:00-04:03
        $this->canonical('fyers', '2026-11-27 04:00:00', 100.5, 7);  // same values as SmartAPI's
        $this->canonical('fyers', '2026-11-27 04:01:00', 100.75);    // the live Fyers value differed (e.g. 15:29)
        $this->canonical('smartapi', '2026-11-27 03:59:00', 200);    // the primary's own minute: never touched,
        $this->bar('smartapi', '2026-11-27 03:59:00', 250);          // even when its settled copy differs
        $this->canonical('fyers', '2026-11-27 04:02:00', 100.5);     // SmartAPI has no copy: stays Fyers
        $this->canonical('fyers', '2026-11-26 04:00:00', 300);       // another day: not this run's

        $out = app(DaySettler::class)->promote(CarbonImmutable::parse('2026-11-27 12:00', 'Asia/Kolkata'));

        $this->assertSame(['promoted' => 2, 'restated' => 1, 'instruments' => 1], $out);
        $row = fn (string $ts) => DB::table('instrument_bars')->where('instrument_id', $this->gold)->where('ts_utc', $ts)->first();
        $this->assertSame(['smartapi', 0, 7], [$row('2026-11-27 04:00:00')->provider, (int) $row('2026-11-27 04:00:00')->revision,
            (int) $row('2026-11-27 04:00:00')->open_interest]);   // relabelled; open interest kept; no value changed
        $this->assertSame(['smartapi', 1, 100.5], [$row('2026-11-27 04:01:00')->provider, (int) $row('2026-11-27 04:01:00')->revision,
            (float) $row('2026-11-27 04:01:00')->close]);         // restated: recorded in revision
        $this->assertSame(['smartapi', 200.0], [$row('2026-11-27 03:59:00')->provider, (float) $row('2026-11-27 03:59:00')->close]);
        $this->assertSame('fyers', $row('2026-11-27 04:02:00')->provider);
        $this->assertSame([300.0, 'fyers'], [(float) $row('2026-11-26 04:00:00')->close, $row('2026-11-26 04:00:00')->provider]);
        $this->assertSame(100.75, (float) DB::table('instrument_bars_raw')->where('provider', 'fyers')
            ->where('ts_utc', '2026-11-27 04:01:00')->value('close'), 'the fallback\'s own copy is kept');

        $again = app(DaySettler::class)->promote(CarbonImmutable::parse('2026-11-27 12:00', 'Asia/Kolkata'));
        $this->assertSame(['promoted' => 0, 'restated' => 0, 'instruments' => 0], $again);
        config(['marketdata.dataset.promote_from' => []]);
        $this->canonical('fyers', '2026-11-27 04:05:00', 1);
        $this->artisan('market:dataset promote --date=2026-11-27')
            ->expectsOutputToContain('"promoted":{"promoted":0,"restated":0,"instruments":0}')->assertSuccessful();
    }

    public function test_the_dataset_command_prints_one_json_status_line(): void
    {
        $this->day('2026-11-27');
        $this->artisan('market:dataset reconcile --date=2026-11-27')->assertSuccessful();
        $this->artisan('market:dataset status --date=2026-11-27')
            ->expectsOutputToContain('"short":[{"type":"bars","scope":"MCX:GOLD:FUT:20270205","primary":"smartapi","have":2,"expected":3,"others":{"fyers":3}}]')
            ->assertSuccessful();
    }
}
