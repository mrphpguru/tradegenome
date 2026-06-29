<?php

namespace App\Domain\MarketData\Acquisition\DTOs;

/**
 * A provider's current health, derived from recent sync_runs.
 */
final readonly class ProviderHealth
{
    public function __construct(
        public string $provider,
        public string $status,        // healthy|degraded|down|rate_limited|unknown
        public bool $healthy,
        public ?float $errorRatePct,
        public ?int $avgLatencyMs,
        public int $recentRuns,
        public bool $rateLimited,
        public ?string $lastOkAt,
        public ?string $detail,
    ) {}
}
