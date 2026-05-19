<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Analytics\Enums\MetricKey;
use Carbon\CarbonImmutable;

/**
 * Two-sided cohort comparison: trader executions split by a predicate
 * into "matching" and "complement", with each side's metrics computed
 * independently and a per-metric delta (matching - complement).
 *
 * The trader (or a future visualization) interprets the delta. The
 * analytics layer never labels a delta as "significant" — sample sizes
 * are reported so the reader judges for themselves.
 */
final readonly class CohortReport
{
    /**
     * @param  array<value-of<MetricKey>, MetricValue>  $delta
     */
    public function __construct(
        public string $name,
        public Period $period,
        public Scope $scope,
        public CarbonImmutable $dataAsOf,
        public CohortReportRow $matching,
        public CohortReportRow $complement,
        public array $delta,
    ) {
    }
}
