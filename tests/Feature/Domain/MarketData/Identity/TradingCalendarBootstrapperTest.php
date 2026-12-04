<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Models\TradingCalendarDay;
use App\Domain\MarketData\Identity\Services\TradingCalendarBootstrapper;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

class TradingCalendarBootstrapperTest extends TestCase
{
    use RefreshDatabase;
    use SeedsCanonicalInstrument;

    public function test_it_derives_trading_days_for_a_segment_from_observed_candles(): void
    {
        $instrument = $this->seedCanonicalInstrument('SENSEX', 'index', 'BSE_IDX', 'BSE');
        foreach (['2026-06-22 03:45:00', '2026-06-22 03:46:00', '2026-06-24 03:45:00'] as $ts) {  // 09:15 IST = 03:45 UTC
            DB::table('instrument_bars')->insert(['instrument_id' => $instrument->id, 'granularity' => 'm1', 'ts_utc' => $ts,
                'open' => 80000, 'high' => 80010, 'low' => 79990, 'close' => 80000, 'volume' => 1, 'provider' => 'smartapi',
                'grade' => 0, 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }

        $count = app(TradingCalendarBootstrapper::class)->bootstrap($instrument->segment);

        $this->assertSame(2, $count); // two distinct trading dates
        $this->assertSame(2, TradingCalendarDay::where('exchange_segment_id', $instrument->exchange_segment_id)->where('is_trading_day', true)->count());
        $this->assertNotNull(TradingCalendarDay::where('exchange_segment_id', $instrument->exchange_segment_id)->whereDate('date', '2026-06-22')->first());
    }

    private function bar($instrument, string $tsUtc): void
    {
        DB::table('instrument_bars')->insert(['instrument_id' => $instrument->id, 'granularity' => 'm1', 'ts_utc' => $tsUtc,
            'open' => 22000, 'high' => 22010, 'low' => 21990, 'close' => 22000, 'volume' => 1, 'provider' => 'smartapi',
            'grade' => 0, 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function bhavcopy(string $underlying, string $day): void
    {
        DB::table('option_chain_captures')->insert(['underlying' => $underlying, 'exchange' => 'nse_fo', 'expiry_date' => $day,
            'captured_at' => "{$day} 10:00:00", 'leg_count' => 0, 'status' => 'ok', 'source' => 'bhavcopy',
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function day(int $segmentId, string $day): ?TradingCalendarDay
    {
        return TradingCalendarDay::where('exchange_segment_id', $segmentId)->whereDate('date', $day)->first();
    }

    public function test_history_writes_the_nse_calendar_from_bars_bhavcopy_and_the_catalog_special_sessions(): void
    {
        $nifty = $this->seedCanonicalInstrument('NIFTY', 'index', 'NSE_IDX', 'NSE');
        $seg = $nifty->exchange_segment_id;
        $this->bar($nifty, '2026-07-14 03:37:00');   // 09:07 IST pre-open minute: never the session open
        $this->bar($nifty, '2026-07-14 06:00:00');   // a normal Tuesday
        $this->bhavcopy('NIFTY', '2026-07-15');      // Wednesday: option files, no bars -> a trading day with a data gap
        // Thursday 2026-07-16: nothing -> a holiday
        $this->bar($nifty, '2026-11-08 08:50:00');   // Sunday muhurat 14:20 IST (catalog special session)
        TradingCalendarDay::create(['exchange_segment_id' => $seg, 'date' => '2026-07-17', 'is_trading_day' => false,
            'session_open' => '09:15:00', 'session_close' => '15:30:00', 'special_session' => false, 'source' => 'fyers-history']);

        $out = app(TradingCalendarBootstrapper::class)->history($nifty->segment, 'nse',
            CarbonImmutable::parse('2026-07-13'), CarbonImmutable::parse('2026-11-08'), ['NIFTY']);

        $tue = $this->day($seg, '2026-07-14');
        $this->assertTrue((bool) $tue->is_trading_day);
        $this->assertSame(['09:15:00', '15:30:00', 'observed'], [(string) $tue->session_open, (string) $tue->session_close, $tue->source]);
        $this->assertSame([true, 'bhavcopy'], [(bool) $this->day($seg, '2026-07-15')->is_trading_day, $this->day($seg, '2026-07-15')->source]);
        $this->assertSame([false, 'no-data'], [(bool) $this->day($seg, '2026-07-16')->is_trading_day, $this->day($seg, '2026-07-16')->source]);
        $this->assertSame('fyers-history', $this->day($seg, '2026-07-17')->source);          // the keeper's row is kept
        $this->assertNull($this->day($seg, '2026-07-18'));                                    // a plain Saturday: no row
        $sun = $this->day($seg, '2026-11-08');
        $this->assertSame([true, '14:20:00', '15:30:00', true, 'catalog-special'],
            [(bool) $sun->is_trading_day, (string) $sun->session_open, (string) $sun->session_close, (bool) $sun->special_session, $sun->source]);
        $this->assertSame(['2026-07-15'], $out['gaps']);
        $this->assertSame(1, $out['kept']);

        $again = app(TradingCalendarBootstrapper::class)->history($nifty->segment, 'nse',
            CarbonImmutable::parse('2026-07-13'), CarbonImmutable::parse('2026-11-08'), ['NIFTY']);
        $this->assertSame([], $again['written']);                                            // idempotent
    }

    public function test_history_dry_run_writes_nothing(): void
    {
        $nifty = $this->seedCanonicalInstrument('NIFTY', 'index', 'NSE_IDX', 'NSE');
        $this->bar($nifty, '2026-07-14 06:00:00');
        $out = app(TradingCalendarBootstrapper::class)->history($nifty->segment, 'nse',
            CarbonImmutable::parse('2026-07-13'), CarbonImmutable::parse('2026-07-14'), [], true);
        $this->assertCount(2, $out['written']);
        $this->assertSame(0, TradingCalendarDay::count());
    }

    public function test_history_corrects_a_holiday_row_on_a_day_with_bars(): void
    {
        $nifty = $this->seedCanonicalInstrument('NIFTY', 'index', 'NSE_IDX', 'NSE');
        $seg = $nifty->exchange_segment_id;
        $this->bar($nifty, '2026-11-25 06:00:00');
        TradingCalendarDay::create(['exchange_segment_id' => $seg, 'date' => '2026-11-25', 'is_trading_day' => false,
            'session_open' => '09:15:00', 'session_close' => '15:30:00', 'special_session' => false, 'source' => 'fyers-market-status']);

        $out = app(TradingCalendarBootstrapper::class)->history($nifty->segment, 'nse',
            CarbonImmutable::parse('2026-11-25'), CarbonImmutable::parse('2026-11-25'));

        $row = $this->day($seg, '2026-11-25');
        $this->assertSame([true, 'observed'], [(bool) $row->is_trading_day, $row->source]);
        $this->assertStringContainsString('corrected', $out['written'][0]);
    }

    public function test_history_reports_a_weekend_session_the_catalog_does_not_know(): void
    {
        $nifty = $this->seedCanonicalInstrument('NIFTY', 'index', 'NSE_IDX', 'NSE');
        $this->bar($nifty, '2027-03-06 04:00:00');   // a Saturday with bars, not in the catalog
        $out = app(TradingCalendarBootstrapper::class)->history($nifty->segment, 'nse',
            CarbonImmutable::parse('2027-03-05'), CarbonImmutable::parse('2027-03-07'));
        $this->assertSame(['2027-03-06'], $out['unknown']);
        $this->assertNull($this->day($nifty->exchange_segment_id, '2027-03-06'));   // never guessed into the calendar
    }
}
