<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Services\DataQuality;
use App\Domain\MarketData\Services\FeedHealth;
use App\Domain\MarketData\Services\SchedulerHealth;
use App\Livewire\Market\DataQualityPanel;
use App\Livewire\Market\FeedStatus;
use App\Livewire\Market\SchedulerStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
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

    /**
     * Freeze the clock AND define the schedule again under it: Laravel's ->between() reads the clock once, when the
     * schedule is defined (at app boot here), not when the gate runs — so without this the result follows the real
     * clock (the tests failed whenever they ran outside 09:00–23:35 IST).
     */
    private function atTime(CarbonImmutable $at): void
    {
        $this->travelTo($at);
        ScheduleFacade::swap(new Schedule('Asia/Kolkata'));  // container + facade (routes/console.php adds through the facade)
    }

    public function test_scheduler_health_reads_idle_on_weekend(): void
    {
        $this->atTime(CarbonImmutable::parse('2026-07-11 12:00', 'Asia/Kolkata')); // Saturday

        $snap = app(SchedulerHealth::class)->snapshot();

        config(['marketdata.capture.enabled' => true]);
        $this->assertFalse($snap['anyMarketOpen']);
        $this->assertNotEmpty($snap['jobs']);  // every scheduled event is listed
        $snap = app(SchedulerHealth::class)->snapshot();
        $minute = collect($snap['jobs'])->first(fn ($j) => str_starts_with($j['command'], 'market:capture-chains'));
        $this->assertSame('waiting', $minute['status']);  // a minute job with every market closed
    }

    public function test_scheduler_health_flags_stalled_minute_job_during_open_market(): void
    {
        $this->atTime(CarbonImmutable::parse('2026-07-13 12:00', 'Asia/Kolkata')); // Monday, NSE open, no data seeded

        config(['marketdata.capture.enabled' => true]);
        $snap = app(SchedulerHealth::class)->snapshot();
        // the schedule adds options (--session, --provider); the freshness check goes by the bare command (F51 review)
        $capture = collect($snap['jobs'])->first(fn ($j) => str_starts_with($j['command'], 'market:capture-chains'));

        $this->assertTrue($snap['anyMarketOpen']);
        $this->assertSame('stalled', $capture['status']);
        $this->assertFalse($snap['healthy']);
    }

    public function test_data_quality_warns_on_an_empty_watch_set_and_reports_bar_history(): void
    {
        $snap = app(DataQuality::class)->snapshot();
        $byLabel = collect($snap['checks'])->keyBy('label');

        $this->assertSame('warn', $byLabel['Watch set populated']['status']);
        $this->assertSame('—', $byLabel['Bar history (m1)']['value']);  // nothing stored yet
        $this->assertFalse($snap['healthy']);
    }

    public function test_data_quality_panel_renders(): void
    {
        Livewire::actingAs(User::factory()->create())->test(DataQualityPanel::class)
            ->assertOk()->assertSeeText('Data Quality')->assertSeeText('Watch set populated');
    }

    public function test_scheduler_status_page_renders(): void
    {
        $this->atTime(CarbonImmutable::parse('2026-07-11 12:00', 'Asia/Kolkata'));

        Livewire::actingAs(User::factory()->create())->test(SchedulerStatus::class)
            ->assertOk()
            ->assertSeeText('Scheduler Health')
            ->assertSeeText('market:capture-chains');
    }
}
