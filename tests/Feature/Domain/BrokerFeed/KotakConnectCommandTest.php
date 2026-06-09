<?php

namespace Tests\Feature\Domain\BrokerFeed;

use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Models\BrokerSession;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KotakConnectCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(
            KotakNeoSidecarClient::class,
            new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5),
        );
    }

    public function test_successful_login_writes_an_active_kotak_marker_for_the_sweep(): void
    {
        $user = User::factory()->create();

        Http::fake([
            'http://sidecar.test/session/login' => Http::response(
                ['connected' => true, 'since' => '2026-06-09T15:59:31Z'],
                200,
            ),
        ]);

        $this->artisan('kotak:connect', ['--user' => $user->id])->assertSuccessful();

        // The live session lives in the sidecar, but the sweep discovers
        // connected users via broker_sessions — so a tokenless active marker
        // must exist, or `broker:sync-executions --all` silently skips Kotak.
        $marker = BrokerSession::query()
            ->where('user_id', $user->id)
            ->where('provider', BrokerProvider::KotakNeo->value)
            ->first();

        $this->assertNotNull($marker);
        $this->assertSame(BrokerSessionStatus::Active, $marker->status);
        $this->assertNull($marker->jwt_token);
    }

    public function test_failed_login_does_not_write_a_marker(): void
    {
        $user = User::factory()->create();

        Http::fake([
            'http://sidecar.test/session/login' => Http::response(['detail' => 'bad totp'], 400),
        ]);

        $this->artisan('kotak:connect', ['--user' => $user->id])->assertFailed();

        $this->assertDatabaseMissing('broker_sessions', [
            'user_id'  => $user->id,
            'provider' => BrokerProvider::KotakNeo->value,
        ]);
    }
}
