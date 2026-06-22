<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Domain\MarketData\Services\MarketClock;
use Carbon\CarbonImmutable;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\TestCase;

class MarketClockTest extends TestCase
{
    /** Seed the bound provider with candles whose last bar lands at $end. */
    private function provider(?CarbonImmutable $end, int $bars = 20): void
    {
        $candles = $end === null ? [] : CandleSeriesFactory::uptrend($bars, 100, 1, $end->subMinutes(5 * ($bars - 1)));
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider($candles));
    }

    private function clock(): MarketClock
    {
        return $this->app->make(MarketClock::class);
    }

    public function test_market_open_uses_now(): void
    {
        $now = CarbonImmutable::create(2026, 6, 19, 14, 0, 0, 'Asia/Kolkata');
        $this->provider($now); // latest candle is at now → live

        $this->assertSame($now->getTimestamp(), $this->clock()->evaluationTime('NIFTY', $now)->getTimestamp());
    }

    public function test_market_closed_uses_latest_candle(): void
    {
        $lastBar = CarbonImmutable::create(2026, 6, 19, 15, 25, 0, 'Asia/Kolkata'); // Friday close
        $now = CarbonImmutable::create(2026, 6, 22, 9, 0, 0, 'Asia/Kolkata');       // Monday (closed pre-open)
        $this->provider($lastBar);

        $this->assertSame($lastBar->getTimestamp(), $this->clock()->evaluationTime('NIFTY', $now)->getTimestamp());
    }

    public function test_no_candles_falls_back_to_now(): void
    {
        $now = CarbonImmutable::create(2026, 6, 22, 9, 0, 0, 'Asia/Kolkata');
        $this->provider(null); // no data

        $this->assertSame($now->getTimestamp(), $this->clock()->evaluationTime('NIFTY', $now)->getTimestamp());
    }

    public function test_genuinely_stale_data_falls_back_to_now_so_the_engine_can_flag_it(): void
    {
        $now = CarbonImmutable::create(2026, 6, 22, 9, 0, 0, 'Asia/Kolkata');
        $lastBar = $now->subDays(5); // older than the recent-session window → broken feed
        $this->provider($lastBar);

        // Anchoring to now() lets MSE's own STALE_DATA guard fire — the clock never hides it.
        $this->assertSame($now->getTimestamp(), $this->clock()->evaluationTime('NIFTY', $now)->getTimestamp());
    }
}
