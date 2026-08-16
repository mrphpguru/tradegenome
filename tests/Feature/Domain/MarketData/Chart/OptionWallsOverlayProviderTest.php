<?php

namespace Tests\Feature\Domain\MarketData\Chart;

use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Enums\OverlayCadence;
use App\Domain\MarketData\Chart\Overlays\Providers\OptionWallsOverlayProvider;
use App\Domain\MarketData\Chart\Query\ChartReadModel;
use App\Domain\MarketData\Context\InstrumentContextResolver;
use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Sprint 9 — the overlay pipeline validation. Proves Option Walls flows end to end:
 * InstrumentContext → OptionWallsOverlayProvider → ChartOverlayRegistry → ChartReadModel → payload.
 *
 * The key architectural assertion is context-scoping: the provider draws the FRONT expiry's walls
 * (the same expiry every other card resolves), never an arbitrary captured expiry — the guarantee
 * docs/architecture/MARKET_CONTEXT.md exists to enforce, now covered for the chart read path too.
 */
class OptionWallsOverlayProviderTest extends TestCase
{
    use RefreshDatabase;

    private function freeze(): void
    {
        // 11:30 IST — the capture's IST session date and its UTC-stored date coincide.
        $this->travelTo(CarbonImmutable::parse('2026-07-22 06:00:00'));
    }

    private function seedCapture(string $expiry, string $status = 'ok'): void
    {
        OptionChainCapture::create([
            'underlying' => 'TWALL', 'exchange' => 'nse_fo',
            'expiry_date' => $expiry,
            'captured_at' => CarbonImmutable::now()->subMinutes(2),
            'future_ref' => 24000, 'atm_strike' => 24000, 'leg_count' => 40,
            'status' => $status, 'source' => 'kotak',
        ]);
    }

    private function seedWallFact(string $type, string $expiry, float $price, array $attributes = []): void
    {
        DB::table('option_structure_facts')->insert([
            'fact_id' => $type.'-'.$expiry.'-'.$price,
            'fact_type' => $type,
            'underlying' => 'TWALL',
            'series' => $expiry,
            'cadence' => '5m',
            'formed_at_index' => 1,
            'formed_at_ts' => CarbonImmutable::now()->subMinutes(2),
            'confirmed_at_index' => 1,
            'confirmed_at_ts' => CarbonImmutable::now()->subMinutes(2),
            'price_ref' => json_encode(['values' => ['price' => $price]]),
            'attributes' => json_encode($attributes),
            'layer' => 2,
            'detector' => 'test',
            'primitives_version' => 'v1',
            'band_config_version' => 'v1',
            'schema_version' => 'v1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function window(): ChartWindow
    {
        return new ChartWindow('TWALL', Timeframe::M5, CarbonImmutable::now()->subDay(), CarbonImmutable::now(), 1000);
    }

    public function test_emits_a_line_per_wall_with_identity_and_meta(): void
    {
        $this->freeze();
        $expiry = CarbonImmutable::now()->addDays(7)->toDateString();
        $this->seedCapture($expiry);
        $this->seedWallFact('option.call_wall', $expiry, 24500, ['oi' => 4500000, 'intent' => 'defending']);
        $this->seedWallFact('option.put_wall', $expiry, 23500, ['oi' => 3900000, 'intent' => 'covering']);
        $this->seedWallFact('option.max_pain', $expiry, 24000);

        $ctx = app(InstrumentContextResolver::class)->resolve('TWALL');
        $set = app(OptionWallsOverlayProvider::class)->collect($ctx, $this->window());
        $out = $set->toArray();

        $this->assertSame('option-walls', $out['key']);
        $this->assertCount(3, $out['lines']);

        $byId = collect($out['lines'])->keyBy('id');
        $this->assertSame(24500.0, $byId['call-wall']['price']);
        $this->assertSame('dashed', $byId['call-wall']['style']);
        $this->assertSame(4500000, $byId['call-wall']['meta']['oi']);
        $this->assertSame('defending', $byId['call-wall']['meta']['intent']);
        $this->assertSame(23500.0, $byId['put-wall']['price']);
        $this->assertSame(24000.0, $byId['max-pain']['price']);
        $this->assertSame('dotted', $byId['max-pain']['style']);
    }

    public function test_declares_per_capture_cadence_and_interaction_capability(): void
    {
        $provider = app(OptionWallsOverlayProvider::class);

        $this->assertSame(OverlayCadence::PerCapture, $provider->cadence());
        $this->assertTrue($provider->capabilities()->supportsInteraction);
        $this->assertTrue($provider->capabilities()->supportsLive);
        $this->assertFalse($provider->capabilities()->supportsReplay);
    }

    public function test_empty_when_no_wall_facts_exist(): void
    {
        $this->freeze();
        $this->seedCapture(CarbonImmutable::now()->addDays(7)->toDateString());

        $ctx = app(InstrumentContextResolver::class)->resolve('TWALL');
        $set = app(OptionWallsOverlayProvider::class)->collect($ctx, $this->window());

        $this->assertTrue($set->isEmpty());
    }

    public function test_draws_the_front_expiry_not_an_arbitrary_captured_one(): void
    {
        $this->freeze();
        $front = CarbonImmutable::now()->addDays(7)->toDateString();
        $far = CarbonImmutable::now()->addDays(35)->toDateString();
        $this->seedCapture($front);
        $this->seedCapture($far);
        $this->seedWallFact('option.call_wall', $front, 24500);
        $this->seedWallFact('option.call_wall', $far, 26000); // must NOT be the one drawn

        $ctx = app(InstrumentContextResolver::class)->resolve('TWALL');
        $set = app(OptionWallsOverlayProvider::class)->collect($ctx, $this->window());

        $call = collect($set->toArray()['lines'])->firstWhere('id', 'call-wall');
        $this->assertSame(24500.0, $call['price']); // front expiry, per InstrumentContext
    }

    public function test_the_registered_overlay_reaches_the_chart_read_payload(): void
    {
        $this->freeze();
        $expiry = CarbonImmutable::now()->addDays(7)->toDateString();
        $this->seedCapture($expiry);
        $this->seedWallFact('option.call_wall', $expiry, 24500, ['oi' => 4500000]);

        // Candles so ChartReadModel has bars to shape (empty bars → empty read, no overlays).
        $candles = [];
        for ($i = 6; $i >= 1; $i--) {
            $candles[] = new Candle(CarbonImmutable::now()->subMinutes($i * 5), '24000', '24100', '23900', '24050', '1000');
        }
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider($candles));

        $read = app(ChartReadModel::class)->for('TWALL', '5m');

        $this->assertNotSame([], $read->overlays);
        $this->assertSame('option-walls', $read->overlays[0]['key']);
        $this->assertSame('per_capture', $read->overlays[0]['cadence']);
        $this->assertSame(24500.0, $read->overlays[0]['lines'][0]['price']);
    }
}
