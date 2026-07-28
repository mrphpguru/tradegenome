<?php

namespace Tests\Feature\Domain\MarketData\MarketServices;

use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\MarketServices\FrontMonthResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Market Services · MS-1 (pure) and MS-2 (explicit as-of, never the clock).
 * See docs/api-work/MARKET_DOMAIN_MODEL_FINAL_SIGNOFF.md §1.
 */
class FrontMonthResolverTest extends TestCase
{
    use RefreshDatabase;

    private int $nseProductId;

    private int $mcxProductId;

    protected function setUp(): void
    {
        parent::setUp();

        $nse = DB::table('exchanges')->insertGetId([
            'code' => 'NSE', 'name' => 'NSE', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR',
            'market_group' => 'india', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $mcx = DB::table('exchanges')->insertGetId([
            'code' => 'MCX', 'name' => 'MCX', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR',
            'market_group' => 'india', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $nseSchedule = DB::table('exchange_segments')->insertGetId([
            'exchange_id' => $nse, 'code' => 'NSE_FO', 'name' => 'NSE F&O', 'kind' => 'derivatives',
            'session_open' => '09:15', 'session_close' => '15:30', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $mcxSchedule = DB::table('exchange_segments')->insertGetId([
            'exchange_id' => $mcx, 'code' => 'MCX_FO', 'name' => 'MCX', 'kind' => 'derivatives',
            'session_open' => '09:00', 'session_close' => '23:30', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->nseProductId = $this->product($nse, $nseSchedule, 'NIFTY_FUT');
        $this->mcxProductId = $this->product($mcx, $mcxSchedule, 'CRUDEOIL_FUT');

        foreach (['2026-07-28', '2026-08-25', '2026-09-29'] as $expiry) {
            $this->contract($this->nseProductId, 'NSE:NIFTY:FUT:'.$expiry, $expiry);
        }
        $this->contract($this->mcxProductId, 'MCX:CRUDEOIL:FUT:2026-08-19', '2026-08-19');
    }

    private function product(int $venueId, int $scheduleId, string $code): int
    {
        return DB::table('products')->insertGetId([
            'exchange_id' => $venueId, 'underlying_id' => 1, 'exchange_segment_id' => $scheduleId,
            'code' => $code, 'name' => $code, 'kind' => 'future', 'quote_currency' => 'INR',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function contract(int $productId, string $key, string $expiry): void
    {
        DB::table('instruments')->insert([
            'underlying_id' => 1, 'product_id' => $productId, 'exchange_segment_id' => 1,
            'kind' => 'future', 'symbol' => $key, 'canonical_key' => $key,
            'expiry_date' => $expiry, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function resolver(): FrontMonthResolver
    {
        return app(FrontMonthResolver::class);
    }

    private function at(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    public function test_it_resolves_the_ladder(): void
    {
        $asOf = $this->at('2026-07-27 06:00');

        $this->assertSame('2026-07-28', $this->resolver()->frontMonth($this->nseProductId, $asOf)->expiry_date->toDateString());
        $this->assertSame('2026-08-25', $this->resolver()->nextMonth($this->nseProductId, $asOf)->expiry_date->toDateString());
        $this->assertSame('2026-09-29', $this->resolver()->farMonth($this->nseProductId, $asOf)->expiry_date->toDateString());
    }

    /**
     * THE ROLL TEST. The same data yields different answers at different as-of instants — which is
     * only possible because the answer is a function of as-of and not of the clock.
     */
    public function test_the_front_month_rolls_with_as_of(): void
    {
        $before = $this->resolver()->frontMonth($this->nseProductId, $this->at('2026-07-27 06:00'));
        $after = $this->resolver()->frontMonth($this->nseProductId, $this->at('2026-07-29 06:00'));

        $this->assertSame('2026-07-28', $before->expiry_date->toDateString());
        $this->assertSame('2026-08-25', $after->expiry_date->toDateString());
    }

    /**
     * The roll happens at the venue's SESSION CLOSE, not at midnight. On expiry day the contract is
     * still the front month during the session and gone after it — treating expiry as end-of-day
     * would place the roll several hours after the market actually rolled.
     */
    public function test_the_roll_happens_at_session_close_not_midnight(): void
    {
        // 2026-07-28, NSE closes 15:30 IST = 10:00 UTC.
        $during = $this->resolver()->frontMonth($this->nseProductId, $this->at('2026-07-28 06:00'));   // 11:30 IST
        $after = $this->resolver()->frontMonth($this->nseProductId, $this->at('2026-07-28 11:00'));    // 16:30 IST

        $this->assertSame('2026-07-28', $during->expiry_date->toDateString(), 'still front during the session');
        $this->assertSame('2026-08-25', $after->expiry_date->toDateString(), 'rolled after the close');
    }

    /** The boundary is per-venue: MCX closes at 23:30 IST, so its contract lives hours longer. */
    public function test_the_close_boundary_follows_the_venue(): void
    {
        // 2026-08-19 17:00 UTC = 22:30 IST — past NSE's close, still inside MCX's session.
        $this->assertNotNull($this->resolver()->frontMonth($this->mcxProductId, $this->at('2026-08-19 17:00')));

        // 18:30 UTC = 00:00 IST next day — MCX has closed.
        $this->assertNull($this->resolver()->frontMonth($this->mcxProductId, $this->at('2026-08-19 18:30')));
    }

    /**
     * MS-2 made explicit: the wall clock is moved to a date on the far side of every expiry in the
     * fixture, and the answer does not move. A resolver that read now() would fail this.
     */
    public function test_the_answer_does_not_depend_on_the_wall_clock(): void
    {
        $asOf = $this->at('2026-07-27 06:00');

        Carbon::setTestNow('2027-01-01 00:00:00');
        $underFutureClock = $this->resolver()->frontMonth($this->nseProductId, $asOf);

        Carbon::setTestNow('2020-01-01 00:00:00');
        $underPastClock = $this->resolver()->frontMonth($this->nseProductId, $asOf);

        Carbon::setTestNow();

        $this->assertSame('2026-07-28', $underFutureClock->expiry_date->toDateString());
        $this->assertSame('2026-07-28', $underPastClock->expiry_date->toDateString());
    }

    public function test_it_returns_null_beyond_the_end_of_the_ladder(): void
    {
        $asOf = $this->at('2026-07-27 06:00');

        $this->assertNull($this->resolver()->nth($this->nseProductId, 3, $asOf));
        $this->assertNull($this->resolver()->nextMonth($this->mcxProductId, $asOf), 'MCX fixture lists one contract');
    }

    /** The reverse lookup — for stamping a fact with the role that was true when it happened. */
    public function test_role_of_reports_the_role_held_at_that_instant(): void
    {
        $july = Instrument::firstWhere('canonical_key', 'NSE:NIFTY:FUT:2026-07-28');
        $august = Instrument::firstWhere('canonical_key', 'NSE:NIFTY:FUT:2026-08-25');

        $this->assertSame('front', $this->resolver()->roleOf($july, $this->at('2026-07-27 06:00')));
        $this->assertSame('next', $this->resolver()->roleOf($august, $this->at('2026-07-27 06:00')));

        // After the roll the SAME August contract is the front month — the role moved, not the identity.
        $this->assertSame('front', $this->resolver()->roleOf($august, $this->at('2026-07-29 06:00')));
        $this->assertNull($this->resolver()->roleOf($july, $this->at('2026-07-29 06:00')), 'expired: holds no role');
    }

    /** MS-1: resolving is a read. It must not write anything. */
    public function test_resolving_writes_nothing(): void
    {
        $before = DB::table('instruments')->count();

        $this->resolver()->ladder($this->nseProductId, $this->at('2026-07-27 06:00'));

        $this->assertSame($before, DB::table('instruments')->count());
        $this->assertSame(0, DB::table('instrument_bars')->count());
    }
}
