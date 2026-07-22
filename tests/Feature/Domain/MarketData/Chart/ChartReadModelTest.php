<?php

namespace Tests\Feature\Domain\MarketData\Chart;

use App\Domain\MarketData\Chart\Query\ChartReadModel;
use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChartReadModelTest extends TestCase
{
    use RefreshDatabase;

    /** Seed a capture so the MarketContext resolves, plus candles for the provider seam. */
    private function seedChart(int $bars = 6): void
    {
        // Freeze to a fixed market-hours instant (11:30 IST) so the capture's IST session date and
        // its UTC-stored date coincide — the resolver anchors the session by IST date.
        $this->travelTo(CarbonImmutable::parse('2026-07-22 06:00:00'));

        OptionChainCapture::create([
            'underlying' => 'TCHART', 'exchange' => 'nse_fo',
            'expiry_date' => CarbonImmutable::now()->addDays(7)->toDateString(),
            'captured_at' => CarbonImmutable::now()->subMinutes(2),
            'future_ref' => 100, 'atm_strike' => 100, 'leg_count' => 2,
            'status' => 'ok', 'source' => 'kotak',
        ]);

        $candles = [];
        for ($i = $bars; $i >= 1; $i--) {
            $t = CarbonImmutable::now()->subMinutes($i * 5);
            $candles[] = new Candle($t, '100.0', '101.0', '99.0', (string) (100 + $i), '1000');
        }
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider($candles));
    }

    public function test_returns_shaped_bars_scoped_to_the_market_context(): void
    {
        $this->seedChart(6);

        $read = app(ChartReadModel::class)->for('TCHART', '5m');

        $this->assertTrue($read->hasData);
        $this->assertSame('TCHART', $read->instrument);
        $this->assertSame('5m', $read->timeframe);
        $this->assertCount(6, $read->bars);
        $this->assertSame([], $read->overlays); // registry is empty in Sprint 8

        // Bars are strictly increasing, keyed time/open/high/low/close, epoch-second time.
        $times = array_column($read->bars, 'time');
        $this->assertSame($times, array_values(array_unique($times)));
        $this->assertTrue($times === array_values(collect($times)->sort()->all()));
        $this->assertEqualsCanonicalizing(['time', 'open', 'high', 'low', 'close'], array_keys($read->bars[0]));
        $this->assertSame($times[count($times) - 1], $read->lastBarTime);
    }

    public function test_empty_when_the_instrument_has_no_context(): void
    {
        // No captures seeded → MarketContext is null → honest empty read.
        $read = app(ChartReadModel::class)->for('NOTHING', '5m');

        $this->assertFalse($read->hasData);
        $this->assertSame([], $read->bars);
        $this->assertNull($read->lastBarTime);
    }

    public function test_unknown_timeframe_falls_back_to_the_default(): void
    {
        $this->seedChart(3);

        $this->assertSame('5m', app(ChartReadModel::class)->for('TCHART', 'banana')->timeframe);
    }

    public function test_tail_returns_only_the_last_bars(): void
    {
        $this->seedChart(6);

        $tail = app(ChartReadModel::class)->for('TCHART', '5m')->tail(2);

        $this->assertCount(2, $tail['bars']);
        $this->assertSame([], $tail['overlays']);
    }
}
