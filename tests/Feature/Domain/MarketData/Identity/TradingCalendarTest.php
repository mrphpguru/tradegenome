<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\TradingCalendarDay;
use App\Domain\MarketData\Identity\Services\TradingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TradingCalendarTest extends TestCase
{
    use RefreshDatabase;

    private ExchangeSegment $segment;
    private TradingCalendar $calendar;

    protected function setUp(): void
    {
        parent::setUp();
        $exchange = Exchange::create(['code' => 'NSE', 'name' => 'NSE']);
        $this->segment = ExchangeSegment::create([
            'exchange_id' => $exchange->id, 'code' => 'NSE_IDX', 'name' => 'NSE Index', 'kind' => 'index',
            'session_open' => '09:15:00', 'session_close' => '15:30:00',
        ]);
        $this->calendar = app(TradingCalendar::class);
    }

    public function test_detects_a_fully_missing_trading_day(): void
    {
        // Three consecutive trading days on the calendar…
        foreach (['2026-06-22', '2026-06-23', '2026-06-24'] as $d) {
            TradingCalendarDay::create([
                'exchange_segment_id' => $this->segment->id, 'date' => $d, 'is_trading_day' => true,
                'session_open' => '09:15:00', 'session_close' => '15:30:00',
            ]);
        }

        // …but data only exists for two of them. The middle day is a FULLY-missing session —
        // the capability the pre-P1 design could not express.
        $missing = $this->calendar->missingTradingDays(
            $this->segment->id,
            CarbonImmutable::parse('2026-06-22'),
            CarbonImmutable::parse('2026-06-24'),
            ['2026-06-22', '2026-06-24'],
        );

        $this->assertSame(['2026-06-23'], $missing);
    }

    public function test_a_holiday_is_not_reported_as_missing(): void
    {
        TradingCalendarDay::create(['exchange_segment_id' => $this->segment->id, 'date' => '2026-06-22', 'is_trading_day' => true, 'session_open' => '09:15:00', 'session_close' => '15:30:00']);
        TradingCalendarDay::create(['exchange_segment_id' => $this->segment->id, 'date' => '2026-06-23', 'is_trading_day' => false]); // holiday

        $missing = $this->calendar->missingTradingDays(
            $this->segment->id,
            CarbonImmutable::parse('2026-06-22'),
            CarbonImmutable::parse('2026-06-23'),
            ['2026-06-22'],
        );

        $this->assertSame([], $missing); // the holiday is not "missing" — it never traded
    }

    public function test_expected_bar_count_from_session_window(): void
    {
        TradingCalendarDay::create(['exchange_segment_id' => $this->segment->id, 'date' => '2026-06-22', 'is_trading_day' => true, 'session_open' => '09:15:00', 'session_close' => '15:30:00']);

        // 09:15–15:30 = 375 minutes → 375 one-minute bars.
        $this->assertSame(375, $this->calendar->expectedBarCount($this->segment->id, CarbonImmutable::parse('2026-06-22'), Granularity::M1));
    }
}
