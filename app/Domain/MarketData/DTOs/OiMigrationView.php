<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The full OI-migration read for an instrument today (MD-3 Phase 1) — assembled from
 * the immutable daily baseline + the latest capture. Carries the migration table, the
 * market-structure summary, writer flow, bull/bear score, support/resistance walls
 * (by OI and by addition), adaptive alerts, and the intraday timeline. Commentary
 * (Phase 2) consumes this; nothing here is stored.
 */
final readonly class OiMigrationView
{
    /**
     * @param  Collection<int, MigrationStrike>  $strikes
     * @param  Collection<int, MigrationStrike>  $supportByOi
     * @param  Collection<int, MigrationStrike>  $supportByAddition
     * @param  Collection<int, MigrationStrike>  $resistanceByOi
     * @param  Collection<int, MigrationStrike>  $resistanceByAddition
     * @param  Collection<int, MigrationAlert>  $alerts
     * @param  Collection<int, MigrationTimelinePoint>  $timeline
     */
    public function __construct(
        public string $instrument,
        public string $expiry,
        public int $currentCaptureId,
        public float $strikeStep,
        public CarbonImmutable $baselineAt,
        public CarbonImmutable $currentAt,
        public ?float $futureRef,
        public Collection $strikes,
        public MarketStructure $structure,
        public FlowAggregation $flow,
        public ?FlowAggregation $recentFlow,    // since the previous capture (incremental)
        public ?string $recentSince,            // prior capture time (HH:MM IST)
        public BullBearScore $score,
        public ?LevelDistance $nearestSupport,
        public ?LevelDistance $nearestResistance,
        public Collection $supportByOi,
        public Collection $supportByAddition,
        public Collection $resistanceByOi,
        public Collection $resistanceByAddition,
        public Collection $alerts,
        public Collection $timeline,
        public array $narrative = [],           // session story: [{time, event}], chronological
    ) {}
}
