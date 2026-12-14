<?php

namespace Tests\Feature\Admin;

use App\Livewire\Market\SentinelChartsCard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/** Mockup 116: the owner restarts Sentinel charts by asking the Feed Guard through its request file. */
class SentinelChartsCardTest extends TestCase
{
    use RefreshDatabase;

    private string $logs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = sys_get_temp_dir().'/tg-charts-'.uniqid();
        File::ensureDirectoryExists($this->logs);
        config(['sentinel.logs_root' => $this->logs]);
        File::put($this->logs.'/feed_health.json', json_encode(['checked_utc' => now()->toIso8601String(), 'markets' => [
            'GOLD' => ['port' => 8766, 'state' => 'ok', 'guard' => null],
            'SILVER' => ['port' => 8772, 'state' => 'ok', 'guard' => 'restarting'],
        ]]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->logs);
        parent::tearDown();
    }

    public function test_the_owner_sees_each_chart_and_asks_the_feed_guard_to_restart(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $c = Livewire::actingAs($owner)->test(SentinelChartsCard::class)
            ->assertSee('Gold')->assertSee('Live')->assertSee('Restarting')->assertDontSee('Bitcoin');

        File::put($this->logs.'/feed_health.json', json_encode(['checked_utc' => now()->toIso8601String(), 'markets' => [
            'GOLD' => ['port' => 8766, 'state' => 'ok', 'guard' => null]]]));
        $c->call('restart', 'xau')->assertSee('Asked the Feed Guard to restart that chart.')->call('restart', 'all')
            ->assertSee('Restart asked by '.$owner->name)->assertSee('Waiting its turn');
        $this->assertSame(['xau', 'all'], json_decode(File::get($this->logs.'/viewer_restart_request.json'), true));

        $c->call('restart', 'nope')->assertSee('Unknown chart: nope');
    }

    public function test_only_the_owner_can_restart(): void
    {
        $user = User::factory()->create(['is_super_admin' => false]);
        Livewire::actingAs($user)->test(SentinelChartsCard::class)->assertDontSee('Restart all charts')
            ->call('restart', 'all')->assertForbidden();
        $this->assertFileDoesNotExist($this->logs.'/viewer_restart_request.json');
    }
}
