<?php

namespace Tests\Feature\Console;

use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CaptureOptionChainsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_self_heals_a_dropped_kotak_session_then_proceeds(): void
    {
        config(['marketdata.capture.enabled' => true, 'brokerfeed.default' => 'kotakneo']);
        Carbon::setTestNow(CarbonImmutable::parse('2026-06-13 10:00', 'Asia/Kolkata')); // weekend → no open markets
        User::factory()->create();

        $this->app->instance(KotakNeoSidecarClient::class, new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5));
        Http::fake(['http://sidecar.test/session/login' => Http::response(['connected' => true], 200)]);

        // Down on the first check, live after the reconnect.
        $sessions = \Mockery::mock(BrokerSessionProvider::class);
        $sessions->shouldReceive('isConnected')->andReturn(false, true);
        $this->app->instance(BrokerSessionProvider::class, $sessions);

        $this->artisan('market:capture-chains')
            ->expectsOutputToContain('attempting reconnect')
            ->expectsOutputToContain('No markets open')
            ->assertExitCode(0);

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/session/login'));
    }

    public function test_fails_when_session_down_and_reconnect_unavailable(): void
    {
        config(['marketdata.capture.enabled' => true, 'brokerfeed.default' => 'smartapi']);

        $sessions = \Mockery::mock(BrokerSessionProvider::class);
        $sessions->shouldReceive('isConnected')->andReturn(false);
        $this->app->instance(BrokerSessionProvider::class, $sessions);

        $this->artisan('market:capture-chains')
            ->expectsOutputToContain('reconnect failed')
            ->assertExitCode(1);
    }
}
