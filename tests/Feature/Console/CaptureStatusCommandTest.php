<?php

namespace Tests\Feature\Console;

use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CaptureStatusCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // collection_policies are the sole authority for what is collected (since 5 Aug 2026): seed the option-chain
        // policies from the configured underlyings, every session on, as `market:seed-option-collection-policies` does.
        $sessions = collect(config('marketdata.capture.underlyings', []))->pluck('session')->filter()->unique()->values()->all();
        app(\App\Domain\MarketData\ControlCenter\MarketUniverseService::class)->seedFromCaptureConfig($sessions);
    }

    private function fakeBroker(bool $connected): void
    {
        $mock = \Mockery::mock(BrokerSessionProvider::class);
        $mock->shouldReceive('isConnected')->andReturn($connected);
        $this->app->instance(BrokerSessionProvider::class, $mock);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_healthy_when_off_hours_and_broker_connected(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-06-13 10:00', 'Asia/Kolkata')); // Saturday
        $this->fakeBroker(true);

        $this->artisan('market:capture-status')
            ->expectsOutputToContain('NATURALGAS')
            ->assertExitCode(0); // all markets closed → idle, not stale
    }

    public function test_fails_when_market_open_but_no_recent_capture(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-06-11 10:00', 'Asia/Kolkata')); // Thursday, mid-session
        $this->fakeBroker(true);

        $this->artisan('market:capture-status')
            ->expectsOutputToContain('STALE')
            ->assertExitCode(1); // open markets with no captures
    }

    public function test_fails_when_broker_disconnected(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-06-13 10:00', 'Asia/Kolkata')); // off-hours
        $this->fakeBroker(false);

        $this->artisan('market:capture-status')->assertExitCode(1);
    }
}
