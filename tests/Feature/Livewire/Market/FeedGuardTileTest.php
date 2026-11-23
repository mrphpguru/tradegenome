<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\MarketData\Provider\Limits\ProviderUsage;
use App\Livewire\Market\OpsCenter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Livewire\Livewire;
use Tests\TestCase;

/** doc 17: the Operations Center shows the Feed Guard from its own state file; the provider cards show requests sent. */
class FeedGuardTileTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tg-guard-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config(['sentinel.logs_root' => $this->dir]);
        Http::fake(['*' => Http::response(['connected' => false], 200)]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function state(array $s): void
    {
        file_put_contents($this->dir.'/chain_health.json', json_encode($s));
    }

    private function tile(): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::actingAs(User::factory()->create())->test(OpsCenter::class);
    }

    public function test_the_tile_says_watching_missing_or_not_running(): void
    {
        $this->state(['checked_utc' => CarbonImmutable::now()->toIso8601String(), 'state' => 'watching',
            'items' => ['NIFTY' => ['incident' => null]]]);
        $this->tile()->assertSeeText('Feed Guard')->assertSeeText('Watching · nothing missing');

        $this->state(['checked_utc' => CarbonImmutable::now()->toIso8601String(), 'state' => 'watching',
            'items' => ['NIFTY' => ['incident' => ['since' => 'x', 'missing' => 2, 'partial' => 0]], 'GOLD' => ['incident' => null]]]);
        $this->tile()->assertSeeText('NIFTY missing minutes');

        $this->state(['checked_utc' => CarbonImmutable::now()->subMinutes(5)->toIso8601String(), 'state' => 'watching']);
        $this->tile()->assertSeeText('Not running');
    }

    public function test_a_provider_snapshot_is_the_last_minute_its_busiest_second_and_today(): void
    {
        Redis::shouldReceive('mget')->andReturn(array_merge(array_fill(0, 59, null), ['7']));
        Redis::shouldReceive('get')->andReturn('147', '2658');

        $this->assertSame(['last_minute' => 147, 'peak_second' => 7, 'today' => 2658], (new ProviderUsage)->snapshot('fyers'));
    }
}
