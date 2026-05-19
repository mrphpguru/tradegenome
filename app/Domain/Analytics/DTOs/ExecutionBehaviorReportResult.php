<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Analytics\Enums\MetricKey;
use Carbon\CarbonImmutable;

/**
 * Narrative-ready report contract: header context (period, scope,
 * dataAsOf, sample size) plus an ordered list of typed rows.
 *
 * This DTO is a long-lived system interface — CLI, Livewire, exports,
 * and future AI layers all consume it. Treat additions as soft (new
 * rows fine) and renames as breaking.
 */
final readonly class ExecutionBehaviorReportResult
{
    /**
     * @param  list<ExecutionBehaviorReportRow>  $rows
     */
    public function __construct(
        public Period $period,
        public Scope $scope,
        public CarbonImmutable $dataAsOf,
        public int $sampleSize,
        public array $rows,
    ) {
    }

    public function row(MetricKey $key): ?ExecutionBehaviorReportRow
    {
        foreach ($this->rows as $row) {
            if ($row->key === $key) {
                return $row;
            }
        }

        return null;
    }
}
