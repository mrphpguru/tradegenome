<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Models\BrokerSession;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Livewire\Market\CaptureStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class CaptureStatusTest extends TestCase
{
    use RefreshDatabase;

    private function fakeSidecar(): void
    {
        $this->app->instance(
            KotakNeoSidecarClient::class,
            new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5),
        );
    }

    public function test_reconnect_logs_in_and_marks_the_session_connected(): void
    {
        $this->fakeSidecar();
        Http::fake([
            'http://sidecar.test/session/login' => Http::response(['connected' => true, 'since' => '2026-06-15T03:15:00Z'], 200),
        ]);

        $user = User::factory()->create();

        Livewire::actingAs($user)->test(CaptureStatus::class)
            ->call('reconnect')
            ->assertSet('flashOk', true);

        $this->assertDatabaseHas('broker_sessions', [
            'user_id' => $user->id,
            'provider' => BrokerProvider::KotakNeo->value,
            'status' => BrokerSessionStatus::Active->value,
        ]);

        Http::assertSent(fn ($request) => $request->hasHeader('X-Sidecar-Key', 'shhh'));
    }

    public function test_reconnect_surfaces_the_error_when_the_sidecar_is_down(): void
    {
        $this->fakeSidecar();
        Http::fake([
            'http://sidecar.test/session/login' => Http::response(['detail' => 'session expired'], 500),
        ]);

        $user = User::factory()->create();

        Livewire::actingAs($user)->test(CaptureStatus::class)
            ->call('reconnect')
            ->assertSet('flashOk', false);

        $this->assertDatabaseMissing('broker_sessions', ['user_id' => $user->id]);
    }
}
