<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Models\TradingCalendarDay;
use App\Domain\MarketData\Identity\Services\TradingCalendarBootstrapper;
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
}
