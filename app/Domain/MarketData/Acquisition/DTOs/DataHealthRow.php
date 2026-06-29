<?php

namespace App\Domain\MarketData\Acquisition\DTOs;

/**
 * Self-monitoring health for one sync unit — answers, per instrument/timeframe: what should exist,
 * what exists, what's missing, last sync, checkpoint + repair status, provider, overall health.
 */
final readonly class DataHealthRow
{
    public function __construct(
        public string $instrument,
        public string $timeframe,
        public string $provider,
        public ?string $coverageStart,
        public ?string $coverageEnd,
        public int $expectedSessions,
        public int $presentSessions,
        public int $missingSessions,
        public int $missingBars,
        public float $completenessPct,
        public ?string $lastSyncedTs,
        public string $checkpointStatus,
        public int $openGaps,
        public int $filledGaps,
        public int $unfillableGaps,
        public ?string $lastSuccessfulSyncAt,
        public string $health,
    ) {}
}
