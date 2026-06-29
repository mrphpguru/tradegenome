<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Identity\Models\TradingCalendarDay;
use App\Domain\MarketData\Identity\Services\TradingCalendarBootstrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

class TradingCalendarBootstrapperTest extends TestCase
{
    use RefreshDatabase;
    use SeedsCanonicalInstrument;

    public function test_it_derives_trading_days_for_a_segment_from_observed_candles(): void
    {
        $instrument = $this->seedCanonicalInstrument('SENSEX', 'index', 'BSE_IDX', 'BSE');
        foreach (['2026-06-22 09:15:00', '2026-06-22 09:16:00', '2026-06-24 09:15:00'] as $ts) {
            MarketCandle::create([
                'instrument' => 'SENSEX', 'segment' => 'bse_idx', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '', 'ts' => $ts,
                'open' => 80000, 'high' => 80010, 'low' => 79990, 'close' => 80000, 'volume' => 1,
            ]);
        }

        $count = app(TradingCalendarBootstrapper::class)->bootstrap($instrument->segment);

        $this->assertSame(2, $count); // two distinct trading dates
        $this->assertSame(2, TradingCalendarDay::where('exchange_segment_id', $instrument->exchange_segment_id)->where('is_trading_day', true)->count());
        $this->assertNotNull(TradingCalendarDay::where('exchange_segment_id', $instrument->exchange_segment_id)->whereDate('date', '2026-06-22')->first());
    }
}
