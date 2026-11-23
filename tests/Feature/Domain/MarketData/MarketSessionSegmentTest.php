<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Market hours come from `exchange_segments` for anything that is not one of the Indian
 * capture-run groupings — so a new venue is onboarded, not coded.
 *
 * The existing keys must keep behaving EXACTLY as before: they gate every capture cycle, and
 * intraday OI is non-backfillable, so a regression here is data lost for good.
 */
class MarketSessionSegmentTest extends TestCase
{
    use RefreshDatabase;

    private MarketSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->session = new MarketSession;
    }

    /** The capture-run keys are unchanged — NSE 09:15–15:30 IST, weekdays only. */
    public function test_existing_capture_keys_are_unchanged(): void
    {
        $monday = fn (string $hm) => CarbonImmutable::parse("2026-08-17 {$hm}", 'Asia/Kolkata');

        $this->assertFalse($this->session->isOpen('nse', $monday('09:14')));
        $this->assertTrue($this->session->isOpen('nse', $monday('09:15')));
        $this->assertTrue($this->session->isOpen('nse', $monday('15:30')));
        $this->assertFalse($this->session->isOpen('nse', $monday('15:31')));

        // MCX runs late; NIFTY shares the NSE clock under its own mutex key.
        $this->assertTrue($this->session->isOpen('mcx', $monday('23:30')));
        $this->assertTrue($this->session->isOpen('nifty', $monday('12:00')));

        $this->assertSame(375, $this->session->sessionMinutes('nse'));
        $this->assertSame(870, $this->session->sessionMinutes('mcx', $monday('12:00')));
    }

    /** Weekends stay closed for the built-in keys. */
    public function test_weekends_are_closed(): void
    {
        $saturday = CarbonImmutable::parse('2026-08-15 12:00', 'Asia/Kolkata');

        $this->assertFalse($this->session->isOpen('nse', $saturday));
        $this->assertNull($this->session->expectedElapsedMinutes('nse', $saturday));
    }

    /**
     * A brand-new venue works with NO code change — and in ITS OWN timezone.
     *
     * 14:00 UTC is 09:30 New York (open) but 19:30 IST (long shut). Reading the hours without the
     * venue's timezone would call this closed, which is how a US market would look permanently
     * dead while its data arrived normally.
     */
    public function test_a_new_venue_resolves_from_exchange_segments_in_its_own_timezone(): void
    {
        $this->seedSegment('NASDAQ', 'America/New_York', 'NASDAQ_EQ', '09:30:00', '16:00:00');

        $duringNewYorkSession = CarbonImmutable::parse('2026-08-17 14:00', 'UTC');

        $this->assertTrue($this->session->isOpen('NASDAQ_EQ', $duringNewYorkSession));
        $this->assertSame(390, $this->session->sessionMinutes('NASDAQ_EQ'));
    }

    /** Outside its own session the new venue is closed. */
    public function test_a_new_venue_is_closed_outside_its_own_hours(): void
    {
        $this->seedSegment('NASDAQ', 'America/New_York', 'NASDAQ_EQ', '09:30:00', '16:00:00');

        // 04:00 UTC = 00:00 New York.
        $this->assertFalse($this->session->isOpen('NASDAQ_EQ', CarbonImmutable::parse('2026-08-17 04:00', 'UTC')));
    }

    /**
     * A segment with no declared hours is CONTINUOUS, not shut.
     *
     * Crypto and FX have null session times; treating that as closed would silently stop
     * collection for every 24/7 market.
     */
    public function test_a_segment_without_declared_hours_is_treated_as_continuous(): void
    {
        $this->seedSegment('BINANCE', 'UTC', 'BINANCE_SPOT', null, null);

        $this->assertTrue($this->session->isOpen('BINANCE_SPOT', CarbonImmutable::parse('2026-08-17 03:00', 'UTC')));
        $this->assertTrue($this->session->isOpen('BINANCE_SPOT', CarbonImmutable::parse('2026-08-17 22:00', 'UTC')));
    }

    /** An unknown key is closed — never guessed open. */
    public function test_an_unknown_session_key_is_closed(): void
    {
        $this->assertFalse($this->session->isOpen('NOT_A_SEGMENT', CarbonImmutable::parse('2026-08-17 12:00', 'UTC')));
        $this->assertNull($this->session->sessionMinutes('NOT_A_SEGMENT'));
    }

    /** Indian segment codes map onto the existing capture-run keys. */
    public function test_segment_codes_map_to_capture_run_keys(): void
    {
        $this->assertSame('nse', $this->session->sessionKeyForSegment('NSE_FO'));
        $this->assertSame('nse', $this->session->sessionKeyForSegment('BSE_FO'));
        $this->assertSame('mcx', $this->session->sessionKeyForSegment('MCX_FO'));
        $this->assertNull($this->session->sessionKeyForSegment('UNKNOWN_SEGMENT'));
    }

    private function seedSegment(string $venue, string $timezone, string $code, ?string $open, ?string $close): void
    {
        $exchangeId = DB::table('exchanges')->insertGetId([
            'code' => $venue, 'name' => $venue, 'country' => 'US',
            'timezone' => $timezone, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('exchange_segments')->insert([
            'exchange_id' => $exchangeId, 'code' => $code, 'name' => $code,
            'kind' => 'equity', 'session_open' => $open, 'session_close' => $close,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
