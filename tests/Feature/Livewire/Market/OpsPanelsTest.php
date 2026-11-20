<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Services\DataQuality;
use App\Domain\MarketData\Services\FeedHealth;
use App\Domain\MarketData\Services\SchedulerHealth;
use App\Livewire\Market\DataQualityPanel;
use App\Livewire\Market\FeedStatus;
use App\Livewire\Market\RepairCenter;
use App\Livewire\Market\SchedulerStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class OpsPanelsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function fakeSidecar(bool $connected): void
    {
        $this->app->instance(
            KotakNeoSidecarClient::class,
            new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5),
        );
        Http::fake([
            'http://sidecar.test/session/status' => Http::response(['connected' => $connected, 'since' => '2026-07-13T03:15:00Z'], 200),
            '*' => Http::response(['connected' => $connected], 200),
        ]);
    }

    public function test_feed_status_renders_both_providers(): void
    {
        $this->fakeSidecar(connected: true);

        Livewire::actingAs(User::factory()->create())->test(FeedStatus::class)
            ->assertOk()
            ->assertSeeText('Feed Status')
            ->assertSeeText('Kotak Neo (sidecar)')
            ->assertSeeText('Angel One SmartAPI');
    }

    public function test_feed_health_marks_kotak_down_when_sidecar_unreachable(): void
    {
        $this->app->instance(KotakNeoSidecarClient::class, new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 1));
        Http::fake(['http://sidecar.test/*' => fn () => throw new \RuntimeException('refused')]);

        $snap = app(FeedHealth::class)->snapshot();
        $kotak = collect($snap['providers'])->firstWhere('key', 'kotakneo');

        $this->assertSame('down', $kotak['status']);
        $this->assertFalse($snap['healthy']);
    }

    public function test_scheduler_health_reads_idle_on_weekend(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-11 12:00', 'Asia/Kolkata')); // Saturday

        $snap = app(SchedulerHealth::class)->snapshot();

        config(['marketdata.legacy_candle_pipeline_enabled' => true]);
        $this->assertFalse($snap['anyMarketOpen']);
        $this->assertNotEmpty($snap['jobs']);  // every scheduled event is listed
        $snap = app(SchedulerHealth::class)->snapshot();
        $minute = collect($snap['jobs'])->first(fn ($j) => str_starts_with($j['command'], 'candles:sync-live'));
        $this->assertSame('waiting', $minute['status']);  // a minute job with every market closed
    }

    public function test_scheduler_health_flags_stalled_minute_job_during_open_market(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13 12:00', 'Asia/Kolkata')); // Monday, NSE open, no data seeded

        config(['marketdata.legacy_candle_pipeline_enabled' => true]);
        $snap = app(SchedulerHealth::class)->snapshot();
        // the schedule adds options (--minutes=10); the freshness check goes by the bare command (F51 review)
        $candles = collect($snap['jobs'])->first(fn ($j) => str_starts_with($j['command'], 'candles:sync-live'));

        $this->assertTrue($snap['anyMarketOpen']);
        $this->assertSame('stalled', $candles['status']);
        $this->assertFalse($snap['healthy']);
    }

    public function test_data_quality_warns_on_empty_watch_set_and_null_identity(): void
    {
        MarketCandle::create([
            'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => '', 'ts' => CarbonImmutable::now(),
            'open' => '100', 'high' => '101', 'low' => '99', 'close' => '100', 'volume' => 0,
        ]); // instrument_id NULL

        $snap = app(DataQuality::class)->snapshot();
        $byLabel = collect($snap['checks'])->keyBy('label');

        $this->assertSame('warn', $byLabel['Watch set populated']['status']);
        $this->assertSame('warn', $byLabel['Candle canonical identity']['status']);
        $this->assertFalse($snap['healthy']);
    }

    public function test_data_quality_panel_and_repair_center_render(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(DataQualityPanel::class)
            ->assertOk()->assertSeeText('Data Quality')->assertSeeText('Open data gaps');

        Livewire::actingAs($user)->test(RepairCenter::class)
            ->assertOk()->assertSeeText('Repair Center')->assertSeeText('No open gaps');
    }

    public function test_scheduler_status_page_renders(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-11 12:00', 'Asia/Kolkata'));

        Livewire::actingAs(User::factory()->create())->test(SchedulerStatus::class)
            ->assertOk()
            ->assertSeeText('Scheduler Health')
            ->assertSeeText('candles:sync-live');
    }
}
