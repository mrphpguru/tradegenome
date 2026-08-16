<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Providers\SmartApiMarketDataProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * SmartAPI reads fromdate/todate as EXCHANGE-LOCAL (IST) wall clock. Callers work in UTC, so the
 * window must be CONVERTED, not merely formatted.
 *
 * Sending UTC shifted every request back 5h30m. A live probe proved it: the same instant window
 * returned 0 candles sent as UTC and 100 sent as IST — so an open session looked empty and futures
 * bars silently stopped at the previous day.
 */
class SmartApiCandleWindowTimezoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_candle_window_is_sent_in_exchange_local_time(): void
    {
        config(['brokerfeed.smartapi' => array_merge((array) config('brokerfeed.smartapi'), [
            'base' => 'https://smartapi.test', 'totp_secret' => 'JBSWY3DPEHPK3PXP',
        ])]);

        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response(
                ['status' => true, 'data' => ['jwtToken' => 'jwt']], 200),
            'https://smartapi.test/rest/secure/angelbroking/historical/v1/getCandleData' => Http::response(
                ['status' => true, 'data' => []], 200),
        ]);

        // 03:45 UTC is 09:15 IST — the NSE open.
        app(SmartApiMarketDataProvider::class)->candlesForToken(
            'NFO', '58072',
            CarbonImmutable::parse('2026-08-06 03:45:00', 'UTC'),
            CarbonImmutable::parse('2026-08-06 10:00:00', 'UTC'),
            Timeframe::M1,
        );

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), 'getCandleData')) {
                return true;
            }

            return ($request->data()['fromdate'] ?? null) === '2026-08-06 09:15'
                && ($request->data()['todate'] ?? null) === '2026-08-06 15:30';
        });
    }
}
