<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\MarketData\Acquisition\Models\ProviderHealthCheck;
use App\Domain\MarketData\Acquisition\Models\SyncRun;
use App\Domain\MarketData\Acquisition\Services\ProviderHealthService;
use App\Domain\MarketData\Provider\Models\Provider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProviderHealthServiceTest extends TestCase
{
    use RefreshDatabase;

    private function seedRun(string $provider, string $status, ?string $error = null, int $durationMs = 100): void
    {
        SyncRun::create([
            'instrument_id' => 1, 'timeframe' => 'm1', 'provider' => $provider, 'kind' => 'daily',
            'status' => $status, 'error' => $error, 'rows_fetched' => 1, 'rows_inserted' => 1,
            'started_at' => CarbonImmutable::now()->subMinutes(2), 'finished_at' => CarbonImmutable::now(),
            'duration_ms' => $durationMs,
        ]);
    }

    public function test_healthy_when_recent_runs_succeed(): void
    {
        foreach (range(1, 8) as $i) {
            $this->seedRun('smartapi', 'ok', durationMs: 200);
        }

        $h = app(ProviderHealthService::class)->evaluate('smartapi');

        $this->assertSame('healthy', $h->status);
        $this->assertSame(0.0, $h->errorRatePct);
        $this->assertSame(200, $h->avgLatencyMs);
        $this->assertTrue($h->healthy);
    }

    public function test_degraded_on_elevated_error_rate(): void
    {
        foreach (range(1, 7) as $i) {
            $this->seedRun('smartapi', 'ok');
        }
        foreach (range(1, 3) as $i) {
            $this->seedRun('smartapi', 'error', 'transient miss');
        }

        $h = app(ProviderHealthService::class)->evaluate('smartapi');

        $this->assertSame('degraded', $h->status); // 30% > 20%
        $this->assertSame(30.0, $h->errorRatePct);
    }

    public function test_down_when_all_recent_runs_fail(): void
    {
        foreach (range(1, 5) as $i) {
            $this->seedRun('smartapi', 'error', 'connection refused');
        }

        $this->assertSame('down', app(ProviderHealthService::class)->evaluate('smartapi')->status);
    }

    public function test_rate_limit_detected_from_error_text(): void
    {
        $this->seedRun('smartapi', 'ok');
        $this->seedRun('smartapi', 'error', 'HTTP 429 access rate exceeding limit');

        $h = app(ProviderHealthService::class)->evaluate('smartapi');

        $this->assertSame('rate_limited', $h->status);
        $this->assertTrue($h->rateLimited);
    }

    public function test_unknown_with_no_runs_and_persists_check_and_provider(): void
    {
        $h = app(ProviderHealthService::class)->evaluate('vendorx');

        $this->assertSame('unknown', $h->status);
        $this->assertSame(1, ProviderHealthCheck::where('provider', 'vendorx')->count());
        $this->assertSame('unknown', Provider::where('key', 'vendorx')->value('status'));
    }
}
