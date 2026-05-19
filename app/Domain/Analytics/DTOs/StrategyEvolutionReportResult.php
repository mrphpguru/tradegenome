<?php

namespace App\Domain\Analytics\DTOs;

use Carbon\CarbonImmutable;

/**
 * Narrative-ready report contract for per-strategy-version comparison
 * within a fixed analysis period.
 *
 * Rows are ordered by version_number ascending so renderers can show
 * evolution left-to-right. Each row's `deltaVsPrior` is the comparison
 * to the immediately previous version in the list (NOT to v1 always —
 * if v1 has no period-bound executions, v2 is the first and its delta
 * is null).
 */
final readonly class StrategyEvolutionReportResult
{
    /**
     * @param  list<StrategyEvolutionReportRow>  $rows
     */
    public function __construct(
        public Period $period,
        public Scope $scope,
        public CarbonImmutable $dataAsOf,
        public int $sampleSize,
        public int $strategyId,
        public string $strategyName,
        public int $minSampleSize,
        public array $rows,
    ) {
    }

    public function row(int $versionNumber): ?StrategyEvolutionReportRow
    {
        foreach ($this->rows as $row) {
            if ($row->versionNumber === $versionNumber) {
                return $row;
            }
        }

        return null;
    }
}
