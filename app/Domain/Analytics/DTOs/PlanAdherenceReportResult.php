<?php

namespace App\Domain\Analytics\DTOs;

use Carbon\CarbonImmutable;

/**
 * Discipline pulse over a period: did the trader write a plan before
 * placing the trade, and at review time did they mark plan adherence
 * as 'yes'.
 *
 *   planCapture          — share of closed executions with planned_entry
 *                          AND planned_stop populated at PLAN time.
 *   subjectiveAdherence  — share of REVIEWED closed executions where
 *                          followed_plan === 'yes' on the current review
 *                          version.
 *
 * Denominators differ deliberately: capture rate uses every closed
 * execution because planning happened before any review existed; the
 * adherence rate uses only reviewed closed executions because there
 * is no trader judgment to bucket without a review version.
 */
final readonly class PlanAdherenceReportResult
{
    public function __construct(
        public Period $period,
        public Scope $scope,
        public CarbonImmutable $dataAsOf,
        public int $closedSampleSize,
        public int $reviewedSampleSize,
        public int $planCapturedCount,
        public int $followedPlanYesCount,
        public MetricValue $planCapture,
        public MetricValue $subjectiveAdherence,
    ) {
    }
}
