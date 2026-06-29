<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\ProviderHealthService;
use Illuminate\Console\Command;

/**
 * Assess + record each provider's health from recent sync telemetry (error rate, latency, last
 * success, rate-limit detection). Persists to providers + provider_health_checks. Scheduled so the
 * platform continuously knows whether each provider is healthy / degraded / rate-limited / down.
 */
class ProviderHealthCommand extends Command
{
    protected $signature = 'market:provider-health';

    protected $description = 'Evaluate + record provider health from recent sync telemetry.';

    public function handle(ProviderHealthService $service): int
    {
        $rows = $service->evaluateAll();
        if ($rows === []) {
            $this->warn('No active providers in the watch set.');

            return self::SUCCESS;
        }

        $this->table(
            ['Provider', 'Status', 'Error%', 'Avg ms', 'Runs', 'Rate-limited', 'Last OK'],
            array_map(fn ($h) => [
                $h->provider, strtoupper($h->status),
                $h->errorRatePct === null ? '—' : number_format($h->errorRatePct, 1),
                $h->avgLatencyMs ?? '—', $h->recentRuns, $h->rateLimited ? 'yes' : 'no', $h->lastOkAt ?? '—',
            ], $rows),
        );

        return self::SUCCESS;
    }
}
