<?php

namespace App\Domain\Analytics\DTOs;

use Carbon\CarbonImmutable;

/**
 * Focused outcome-metrics snapshot for a Scope+Period. Built for the
 * AN-2 insight layer's baseline comparisons — Insight builders need
 * "for this scope and period, give me the few key outcome metrics" in
 * one round trip without composing five separate report calls.
 *
 * Unlike the cohort-based reports, this result is one-sided — no
 * matching/complement, no delta. It's the trader's history snapshot
 * for a given cohort, period in time.
 */
final readonly class OutcomeBaselineResult
{
    public function __construct(
        public Period $period,
        public Scope $scope,
        public CarbonImmutable $dataAsOf,
        public int $sampleSize,
        public MetricValue $expectancy,
        public MetricValue $winRate,
        public MetricValue $averageR,
        public MetricValue $averageHoldMinutes,
        public MetricValue $medianHoldMinutes,
    ) {
    }
}
