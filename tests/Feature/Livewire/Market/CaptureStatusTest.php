<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Models\BrokerSession;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Models\CaptureCompletenessDaily;
use App\Livewire\Market\CaptureStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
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

    public function test_completeness_matrix_renders_scored_days_and_navigates_months(): void
    {
        // The matrix defaults to the CURRENT month, so the scored day has to sit inside it. Freeze
        // the clock rather than seeding a fixed date into whatever month the suite happens to run
        // in — otherwise this passes only while the calendar agrees with the fixture.
        $this->travelTo(CarbonImmutable::parse('2026-06-24 12:00:00'));

        $this->fakeSidecar();
        Http::fake(['*' => Http::response(['connected' => false], 200)]);

        CaptureCompletenessDaily::create([
            'trade_date' => '2026-06-24', 'underlying' => 'NATURALGAS', 'session' => 'mcx',
            'expected_slots' => 175, 'actual_slots' => 172, 'score' => 0.9828,
            'status_ok' => 172, 'status_partial' => 0, 'status_failed' => 0,
            'leg_count_min' => 160, 'baseline_present' => true, 'healthy' => true,
        ]);

        Livewire::actingAs(User::factory()->create())->test(CaptureStatus::class)
            ->assertSet('month', now('Asia/Kolkata')->format('Y-m'))
            ->assertSeeText('Wed 24')
            ->assertSeeText('0.98')
            ->call('prevMonth')
            ->assertSet('month', now('Asia/Kolkata')->subMonth()->format('Y-m'))
            ->assertDontSeeText('Wed 24');
    }
}
