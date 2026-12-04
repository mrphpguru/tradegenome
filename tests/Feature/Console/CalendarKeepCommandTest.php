<?php

namespace Tests\Feature\Console;

use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The feed work keeps the trading calendar current (owner 24 Nov 2026), never leaving a gap the calendar reads as closed. */
class CalendarKeepCommandTest extends TestCase
{
    use RefreshDatabase;

    private function seedCalendar(): array
    {
        $ex = DB::table('exchanges')->insertGetId(['code' => 'NSE', 'name' => 'NSE', 'created_at' => now(), 'updated_at' => now()]);
        $seg = [];
        foreach (['NSE_IDX' => ['09:15:00', '15:30:00'], 'MCX_FUT' => ['09:00:00', '23:30:00']] as $code => [$o, $c]) {
            $seg[$code] = DB::table('exchange_segments')->insertGetId(['exchange_id' => $ex, 'code' => $code, 'name' => $code,
                'kind' => 'index', 'session_open' => $o, 'session_close' => $c, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('trading_calendar')->insert(['exchange_segment_id' => $seg[$code], 'date' => '2026-11-20', 'is_trading_day' => true,
                'session_open' => $o, 'session_close' => $c, 'special_session' => false, 'source' => 'observed', 'created_at' => now(), 'updated_at' => now()]);
        }
        $nifty = DB::table('instruments')->insertGetId(['exchange_segment_id' => $seg['NSE_IDX'], 'kind' => 'index', 'symbol' => 'NIFTY',
            'canonical_key' => 'NSE:NIFTY:INDEX', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('instrument_bars')->insert(['instrument_id' => $nifty, 'granularity' => 'm1', 'ts_utc' => '2026-11-23 04:00:00',
            'open' => 1, 'high' => 1, 'low' => 1, 'close' => 1, 'provider' => 'smartapi', 'created_at' => now(), 'updated_at' => now()]);

        return $seg;
    }

    private function fyersStatus(string $nse, string $mcx): array
    {
        return ['marketStatus' => [
            ['exchange' => 10, 'segment' => 11, 'market_type' => 'NORMAL', 'status' => $nse],
            ['exchange' => 11, 'segment' => 20, 'market_type' => 'NORMAL', 'status' => $mcx],
        ]];
    }

    public function test_past_days_are_filled_from_bars_and_a_weekday_without_bars_asks_fyers(): void
    {
        config(['fyers.sidecar_url' => 'http://fyers.test', 'market_holidays.days' => []]);
        $seg = $this->seedCalendar();
        Http::fake(['fyers.test/history*' => Http::response(['s' => 'no_data', 'candles' => []]),
            'fyers.test/market-status' => Http::response($this->fyersStatus('OPEN', 'OPEN'))]);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-25 08:00', 'Asia/Kolkata'));

        $this->artisan('market:calendar-keep --fill')->assertSuccessful();

        $rows = DB::table('trading_calendar')->where('exchange_segment_id', $seg['NSE_IDX'])->orderBy('date')
            ->get(['date', 'is_trading_day', 'source'])->map(fn ($r) => [substr($r->date, 0, 10), (bool) $r->is_trading_day, $r->source])->all();
        $this->assertSame([['2026-11-20', true, 'observed'], ['2026-11-23', true, 'observed'], ['2026-11-24', false, 'fyers-history']], $rows);
    }

    public function test_moving_captures_outweigh_an_empty_fyers_benchmark(): void
    {
        config(['fyers.sidecar_url' => 'http://fyers.test', 'market_holidays.days' => [],
            'marketdata.capture.underlyings' => [['name' => 'NIFTY', 'session' => 'nse']]]);
        $seg = $this->seedCalendar();
        foreach ([25000, 25010] as $i => $ref) {
            DB::table('option_chain_captures')->insert(['underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => '2026-11-26',
                'captured_at' => '2026-11-24 04:0'.$i.':00', 'future_ref' => $ref, 'source' => 'kotak', 'leg_count' => 2,
                'status' => 'ok', 'created_at' => now(), 'updated_at' => now()]);
        }
        Http::fake(['fyers.test/*' => Http::response(['s' => 'no_data', 'candles' => []])]);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-25 08:00', 'Asia/Kolkata'));
        $this->artisan('market:calendar-keep --fill')->assertSuccessful();
        $row = DB::table('trading_calendar')->where('exchange_segment_id', $seg['NSE_IDX'])->where('date', 'like', '2026-11-24%')->first();
        $this->assertTrue((bool) $row->is_trading_day);
        $this->assertSame('observed-captures', $row->source);
    }

    public function test_frozen_holiday_boards_of_several_expiries_do_not_count_as_trading(): void
    {
        config(['fyers.sidecar_url' => 'http://fyers.test', 'market_holidays.days' => [],
            'marketdata.capture.underlyings' => [['name' => 'NIFTY', 'session' => 'nse']]]);
        $seg = $this->seedCalendar();
        foreach (['2026-11-26' => 25000, '2026-12-31' => 25100] as $exp => $ref) {   // two expiries, each frozen
            foreach ([0, 1] as $i) {
                DB::table('option_chain_captures')->insert(['underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => $exp,
                    'captured_at' => '2026-11-24 04:0'.$i.':00', 'future_ref' => $ref, 'source' => 'kotak', 'leg_count' => 2,
                    'status' => 'ok', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        Http::fake(['fyers.test/*' => Http::response(['s' => 'no_data', 'candles' => []])]);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-25 08:00', 'Asia/Kolkata'));
        $this->artisan('market:calendar-keep --fill')->assertSuccessful();
        $row = DB::table('trading_calendar')->where('exchange_segment_id', $seg['NSE_IDX'])->where('date', 'like', '2026-11-24%')->first();
        $this->assertFalse((bool) $row->is_trading_day);
    }

    public function test_today_fyers_closed_marks_nse_closed_and_mcx_evening_only_and_hours_follow(): void
    {
        config(['fyers.sidecar_url' => 'http://fyers.test', 'market_holidays.days' => []]);
        $this->seedCalendar();
        Http::fake(['fyers.test/market-status' => Http::response($this->fyersStatus('CLOSED', 'CLOSED')),
            'fyers.test/history*' => Http::response(['s' => 'ok', 'candles' => [[1, 1, 1, 1, 1, 1]]])]);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 09:30', 'Asia/Kolkata'));

        $this->artisan('market:calendar-keep')->expectsOutputToContain('"NSE_IDX 2026-11-24 closed (Fyers: CLOSED)"')->assertSuccessful();

        Cache::flush();
        $s = new MarketSession;
        $this->assertFalse($s->isOpen('nse', CarbonImmutable::parse('2026-11-24 11:00', 'Asia/Kolkata')));
        $this->assertFalse($s->isOpen('mcx', CarbonImmutable::parse('2026-11-24 10:00', 'Asia/Kolkata')));
        $this->assertTrue($s->isOpen('mcx', CarbonImmutable::parse('2026-11-24 17:30', 'Asia/Kolkata')));
        $this->assertTrue($s->isOpen('nse', CarbonImmutable::parse('2026-11-25 11:00', 'Asia/Kolkata')));
    }

    public function test_the_evening_session_opening_on_an_evening_only_day_changes_nothing(): void
    {
        config(['fyers.sidecar_url' => 'http://fyers.test', 'market_holidays.days' => []]);
        $this->seedCalendar();
        Http::fake(['fyers.test/market-status' => fn () => Http::response(   // MCX opens at 17:00 on this evening-only day
            now('Asia/Kolkata')->format('H:i') >= '17:00' ? $this->fyersStatus('CLOSED', 'OPEN') : $this->fyersStatus('CLOSED', 'CLOSED'))]);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 09:30', 'Asia/Kolkata'));
        $this->artisan('market:calendar-keep --today')->assertSuccessful();
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 17:03', 'Asia/Kolkata'));
        $this->artisan('market:calendar-keep --today')->expectsOutputToContain('"today":[]')->assertSuccessful();
        Cache::flush();
        $this->assertFalse((new MarketSession)->isOpen('mcx', CarbonImmutable::parse('2026-11-24 10:00', 'Asia/Kolkata')));
    }

    public function test_nothing_is_judged_before_five_minutes_after_the_open(): void
    {
        config(['fyers.sidecar_url' => 'http://fyers.test']);
        $this->seedCalendar();
        Http::fake(['fyers.test/*' => Http::response($this->fyersStatus('CLOSED', 'CLOSED'))]);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 09:02', 'Asia/Kolkata'));
        $this->artisan('market:calendar-keep --today')->assertSuccessful();
        $this->assertSame(0, DB::table('trading_calendar')->where('source', 'fyers-market-status')->count());
    }

    public function test_a_catalog_weekend_special_session_is_filled_as_a_special_trading_day(): void
    {
        // doc 103: the keeper used to skip every weekend, so the Sunday muhurat of 8 Nov 2026 (14:20-15:30) had no row
        config(['fyers.sidecar_url' => 'http://fyers.test', 'market_holidays.days' => []]);
        $seg = $this->seedCalendar();
        DB::table('trading_calendar')->update(['date' => '2026-11-06']);   // the last known day: Friday 6 Nov
        Http::fake(['fyers.test/*' => Http::response(['s' => 'no_data', 'candles' => []])]);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-09 08:00', 'Asia/Kolkata'));

        $this->artisan('market:calendar-keep --fill')->expectsOutputToContain('NSE_IDX 2026-11-08 special 14:20-15:30')->assertSuccessful();

        $nse = DB::table('trading_calendar')->where('exchange_segment_id', $seg['NSE_IDX'])->where('date', 'like', '2026-11-08%')->first();
        $this->assertSame([1, '14:20:00', '15:30:00', 1, 'catalog-special'],
            [(int) $nse->is_trading_day, (string) $nse->session_open, (string) $nse->session_close, (int) $nse->special_session, $nse->source]);
        $this->assertNull(DB::table('trading_calendar')->where('date', 'like', '2026-11-07%')->first());   // a plain Saturday
        $this->assertNull(DB::table('trading_calendar')->where('exchange_segment_id', $seg['MCX_FUT'])->where('date', 'like', '2026-11-08%')->first());
    }

    public function test_after_the_close_a_closed_status_is_not_a_holiday(): void
    {
        // 4 Dec 2026: the keeper ran at ~15:41 IST, Fyers said CLOSED (the session had ended) and every NSE day from
        // 24 Nov was written as a holiday although it had a full day of bars
        config(['fyers.sidecar_url' => 'http://fyers.test', 'market_holidays.days' => []]);
        $seg = $this->seedCalendar();
        Http::fake(['fyers.test/market-status' => Http::response($this->fyersStatus('CLOSED', 'OPEN'))]);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-25 15:41', 'Asia/Kolkata'));

        $this->artisan('market:calendar-keep --today')->assertSuccessful();

        $this->assertNull(DB::table('trading_calendar')->where('exchange_segment_id', $seg['NSE_IDX'])->where('date', 'like', '2026-11-25%')->first());
    }

    public function test_a_closed_status_on_a_day_with_bars_is_not_a_holiday(): void
    {
        config(['fyers.sidecar_url' => 'http://fyers.test', 'market_holidays.days' => []]);
        $seg = $this->seedCalendar();
        $nifty = DB::table('instruments')->where('symbol', 'NIFTY')->value('id');
        DB::table('instrument_bars')->insert(['instrument_id' => $nifty, 'granularity' => 'm1', 'ts_utc' => '2026-11-25 03:46:00',
            'open' => 1, 'high' => 1, 'low' => 1, 'close' => 1, 'provider' => 'smartapi', 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(['fyers.test/market-status' => Http::response($this->fyersStatus('CLOSED', 'OPEN'))]);
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-25 10:00', 'Asia/Kolkata'));

        $this->artisan('market:calendar-keep --today')->assertSuccessful();

        $this->assertNull(DB::table('trading_calendar')->where('exchange_segment_id', $seg['NSE_IDX'])->where('date', 'like', '2026-11-25%')->first());
    }
}
