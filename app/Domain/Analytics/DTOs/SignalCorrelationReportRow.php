<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Behavior\Enums\BehavioralSignalType;

/**
 * One row in a SignalCorrelationReportResult: a single behavioral signal
 * type and the cohort split it produced over the period's closed executions.
 *
 * `sufficientSample` is the load-bearing flag here. The report computes
 * the cohort regardless, but a row below threshold should NOT have its
 * delta surfaced as a visual conclusion. Renderers honour this flag.
 *
 * `description` is descriptive, never causal — see SignalCorrelationReport
 * for the canonical phrasing template.
 */
final readonly class SignalCorrelationReportRow
{
    public function __construct(
        public BehavioralSignalType $signalType,
        public string $label,
        public CohortReport $cohort,
        public bool $sufficientSample,
        public string $description,
    ) {
    }
}
