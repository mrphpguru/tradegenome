<?php

namespace Tests\Feature\Domain\Forex;

use App\Domain\Forex\Models\ForexCandle;
use App\Domain\Forex\Services\ForexCandleSync;
use App\Domain\Forex\Services\ForexProviderRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ForexCandleSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.twelvedata.key' => 'test-key',
            'services.twelvedata.base_url' => 'https://api.twelvedata.com',
        ]);
    }

    private function fakeTimeSeries(): void
    {
        Http::fake([
            'api.twelvedata.com/time_series*' => Http::response([
                'meta' => ['symbol' => 'XAU/USD', 'interval' => '1min'],
                'values' => [
                    ['datetime' => '2026-07-24 09:30:00', 'open' => '2400.10', 'high' => '2401.00', 'low' => '2399.80', 'close' => '2400.50', 'volume' => '0'],
                    ['datetime' => '2026-07-24 09:31:00', 'open' => '2400.50', 'high' => '2402.20', 'low' => '2400.40', 'close' => '2402.00', 'volume' => '0'],
                ],
                'status' => 'ok',
            ], 200),
        ]);
    }

    public function test_it_saves_xauusd_bars_into_the_forex_warehouse(): void
    {
        $this->fakeTimeSeries();

        $count = app(ForexCandleSync::class)->sync(
            'XAU/USD',
            'XAUUSD',
            CarbonImmutable::parse('2026-07-24 09:00:00', 'UTC'),
            CarbonImmutable::parse('2026-07-24 10:00:00', 'UTC'),
        );

        $this->assertSame(2, $count);
        $this->assertDatabaseCount('forex_candles', 2);
        $this->assertDatabaseHas('forex_candles', [
            'instrument' => 'XAUUSD',
            'segment' => 'forex',
            'source' => 'twelvedata',
            'granularity' => 'm1',
            'contract_expiry' => '',
            'close' => '2402.0000',
        ]);
    }

    public function test_re_running_the_same_window_does_not_duplicate(): void
    {
        $this->fakeTimeSeries();

        $window = [CarbonImmutable::parse('2026-07-24 09:00:00', 'UTC'), CarbonImmutable::parse('2026-07-24 10:00:00', 'UTC')];
        app(ForexCandleSync::class)->sync('XAU/USD', 'XAUUSD', ...$window);
        app(ForexCandleSync::class)->sync('XAU/USD', 'XAUUSD', ...$window);

        $this->assertDatabaseCount('forex_candles', 2);
    }

    public function test_the_default_provider_is_registered_and_resolvable(): void
    {
        $registry = app(ForexProviderRegistry::class);

        $this->assertContains('twelvedata', $registry->providers());
        $this->assertSame('twelvedata', $registry->default()->provider());
        $this->assertNull($registry->for('yahoo')); // not registered yet — added as one line later
    }

    public function test_an_unregistered_provider_override_throws(): void
    {
        $this->fakeTimeSeries();

        $this->expectException(\InvalidArgumentException::class);

        app(ForexCandleSync::class)->sync(
            'XAU/USD',
            'XAUUSD',
            CarbonImmutable::parse('2026-07-24 09:00:00', 'UTC'),
            CarbonImmutable::parse('2026-07-24 10:00:00', 'UTC'),
            'yahoo',
        );
    }

    public function test_no_api_key_writes_nothing(): void
    {
        config(['services.twelvedata.key' => null]);
        $this->fakeTimeSeries();

        $count = app(ForexCandleSync::class)->sync(
            'XAU/USD',
            'XAUUSD',
            CarbonImmutable::parse('2026-07-24 09:00:00', 'UTC'),
            CarbonImmutable::parse('2026-07-24 10:00:00', 'UTC'),
        );

        $this->assertSame(0, $count);
        $this->assertDatabaseCount('forex_candles', 0);
    }
}
