<?php

namespace Tests\Feature\Domain\BrokerFeed;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoConnector;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSessionProvider;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiAuthenticator;
use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;
use App\Domain\BrokerFeed\Services\FeedSessionWarmer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeedSessionWarmerTest extends TestCase
{
    use RefreshDatabase;

    /** Real Kotak connector + session over a faked sidecar (the classes are final). */
    private function warmer(): FeedSessionWarmer
    {
        $client = new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5);

        return new FeedSessionWarmer(
            new KotakNeoConnector($client),
            new KotakNeoSessionProvider($client),
            app(SmartApiAuthenticator::class),
            app(BrokerSessionRepository::class),
        );
    }

    public function test_kotak_already_connected_does_not_re_login(): void
    {
        config(['brokerfeed.kotakneo.sidecar_secret' => 'shhh']);
        Http::fake([
            'http://sidecar.test/session/status' => Http::response(['connected' => true], 200),
            'http://sidecar.test/session/login' => Http::response(['connected' => true], 200),
        ]);

        $user = User::factory()->create();
        $results = $this->warmer()->warm(['kotakneo'], $user->id, attempts: 3, backoffMs: 0);

        $this->assertSame('connected', $results[0]->status);
        $this->assertSame('already live', $results[0]->message);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/session/login'));
    }

    public function test_kotak_retries_then_connects_when_sidecar_boots_late(): void
    {
        config(['brokerfeed.kotakneo.sidecar_secret' => 'shhh']);
        Http::fake([
            'http://sidecar.test/session/status' => Http::sequence()
                ->push(['connected' => false], 200)   // first check: not live yet
                ->push(['connected' => true], 200),   // after login: live
            'http://sidecar.test/session/login' => Http::response(['connected' => true, 'since' => '2026-06-25T03:20:00Z'], 200),
        ]);

        $user = User::factory()->create();
        $results = $this->warmer()->warm(['kotakneo'], $user->id, attempts: 3, backoffMs: 0);

        $this->assertSame('connected', $results[0]->status);
        $this->assertSame('logged in', $results[0]->message);
        $this->assertDatabaseHas('broker_sessions', ['user_id' => $user->id, 'provider' => 'kotak_neo', 'status' => 'active']);
    }

    public function test_kotak_fails_after_exhausting_attempts(): void
    {
        config(['brokerfeed.kotakneo.sidecar_secret' => 'shhh']);
        Http::fake([
            'http://sidecar.test/session/status' => Http::response(['connected' => false], 200),
            'http://sidecar.test/session/login' => Http::response(['connected' => false], 200),
        ]);

        $user = User::factory()->create();
        $results = $this->warmer()->warm(['kotakneo'], $user->id, attempts: 2, backoffMs: 0);

        $this->assertSame('failed', $results[0]->status);
        $this->assertSame(2, $results[0]->attempts);
    }

    public function test_unconfigured_providers_are_skipped_not_failed(): void
    {
        config(['brokerfeed.kotakneo.sidecar_secret' => null, 'brokerfeed.smartapi.client_code' => null]);

        $results = $this->warmer()->warm(['kotakneo', 'smartapi'], userId: 1, attempts: 3, backoffMs: 0);

        $this->assertSame('skipped', $results[0]->status);
        $this->assertSame('not configured', $results[0]->message);
        $this->assertSame('skipped', $results[1]->status);
    }

    public function test_unknown_provider_is_skipped(): void
    {
        $results = $this->warmer()->warm(['dhan'], userId: 1, attempts: 1, backoffMs: 0);

        $this->assertSame('skipped', $results[0]->status);
        $this->assertSame('unknown provider', $results[0]->message);
    }
}
