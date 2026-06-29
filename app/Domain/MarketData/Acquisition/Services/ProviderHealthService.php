<?php

namespace App\Domain\MarketData\Acquisition\Services;

use App\Domain\MarketData\Acquisition\DTOs\ProviderHealth;
use App\Domain\MarketData\Acquisition\Models\ProviderHealthCheck;
use App\Domain\MarketData\Acquisition\Models\SyncRun;
use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\Provider\Models\Provider;
use Carbon\CarbonImmutable;

/**
 * Derives each provider's health from the platform's own operational telemetry (recent sync_runs):
 * error rate, average latency, last success, and rate-limit detection. No active network probe is
 * required — the platform watches how its own work is going. The rolled-up status is persisted to
 * `providers` and logged to `provider_health_checks`, and is the signal failover (Increment 4)
 * will act on.
 */
final class ProviderHealthService
{
    /** How many recent runs per provider to assess. */
    private const RECENT_RUNS = 50;

    /** Error-rate (%) at/above which a provider is "degraded". */
    private const DEGRADED_AT = 20.0;

    /** Substrings in a run error that indicate provider rate-limiting. */
    private const RATE_LIMIT_SIGNS = ['rate', '429', 'exceeding', 'too many', 'access rate', 'ab1004', 'throttle'];

    /** @return ProviderHealth[] */
    public function evaluateAll(): array
    {
        $providers = WatchSetEntry::query()->where('is_active', true)->distinct()->pluck('provider')->all();

        return array_map(fn (string $p) => $this->evaluate($p), $providers);
    }

    public function evaluate(string $provider): ProviderHealth
    {
        $runs = SyncRun::query()->where('provider', $provider)->latest('id')->limit(self::RECENT_RUNS)->get();
        $recent = $runs->count();
        $errors = $runs->where('status', 'error');
        $errorRate = $recent > 0 ? round($errors->count() / $recent * 100, 2) : null;
        $avgLatency = $recent > 0 ? (int) round((float) $runs->avg('duration_ms')) : null;
        $rateLimited = $errors->contains(fn (SyncRun $r) => $this->looksRateLimited((string) $r->error));
        $lastOk = SyncRun::query()->where('provider', $provider)->where('status', 'ok')->latest('finished_at')->value('finished_at');

        $status = $this->classify($recent, $errorRate, $rateLimited);
        $detail = match ($status) {
            'unknown' => 'no recent runs',
            'rate_limited' => 'provider rate-limiting detected',
            'down' => 'all recent runs failed',
            'degraded' => "elevated error rate ({$errorRate}%)",
            default => null,
        };

        $health = new ProviderHealth(
            provider: $provider,
            status: $status,
            healthy: $status === 'healthy',
            errorRatePct: $errorRate,
            avgLatencyMs: $avgLatency,
            recentRuns: $recent,
            rateLimited: $rateLimited,
            lastOkAt: $lastOk ? CarbonImmutable::parse($lastOk)->toDateTimeString() : null,
            detail: $detail,
        );

        $this->persist($health);

        return $health;
    }

    private function classify(int $recent, ?float $errorRate, bool $rateLimited): string
    {
        if ($recent === 0 || $errorRate === null) {
            return 'unknown';
        }
        if ($rateLimited && $errorRate > 0) {
            return 'rate_limited';
        }
        if ($errorRate >= 100.0) {
            return 'down';
        }
        if ($errorRate >= self::DEGRADED_AT) {
            return 'degraded';
        }

        return 'healthy';
    }

    private function looksRateLimited(string $error): bool
    {
        $e = strtolower($error);
        foreach (self::RATE_LIMIT_SIGNS as $sign) {
            if (str_contains($e, $sign)) {
                return true;
            }
        }

        return false;
    }

    private function persist(ProviderHealth $h): void
    {
        $now = CarbonImmutable::now();

        ProviderHealthCheck::create([
            'provider' => $h->provider, 'status' => $h->status, 'healthy' => $h->healthy,
            'error_rate' => $h->errorRatePct, 'avg_latency_ms' => $h->avgLatencyMs, 'recent_runs' => $h->recentRuns,
            'rate_limited' => $h->rateLimited, 'last_ok_at' => $h->lastOkAt, 'detail' => $h->detail, 'checked_at' => $now,
        ]);

        Provider::query()->updateOrCreate(
            ['key' => $h->provider],
            ['name' => Provider::where('key', $h->provider)->value('name') ?? ucfirst($h->provider), 'status' => $h->status, 'last_health_at' => $now],
        );
    }
}
