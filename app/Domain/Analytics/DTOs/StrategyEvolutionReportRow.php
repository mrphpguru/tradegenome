<?php

namespace App\Domain\Analytics\DTOs;

use Carbon\CarbonImmutable;

/**
 * One row in a StrategyEvolutionReportResult: a single strategy version
 * with its metrics computed over the period.
 *
 * Unlike CohortReportRow, this row is a one-sided observation — there
 * is no matching/complement here. Comparisons across versions are made
 * via `deltaVsPrior` (current value − prior version value).
 *
 * `deltaVsPrior` is null for the earliest version in the dataset. The
 * delta's sample size is `min(this.sampleSize, prior.sampleSize)` per
 * metric, matching the CohortAnalyzer convention.
 */
final readonly class StrategyEvolutionReportRow
{
    /**
     * @param  array<value-of<\App\Domain\Analytics\Enums\MetricKey>, MetricValue>  $metrics
     * @param  ?array<value-of<\App\Domain\Analytics\Enums\MetricKey>, MetricValue> $deltaVsPrior
     */
    public function __construct(
        public int $versionId,
        public int $versionNumber,
        public ?CarbonImmutable $effectiveFrom,
        public string $label,
        public int $sampleSize,
        public array $metrics,
        public ?array $deltaVsPrior,
    ) {
    }

    public function metric(\App\Domain\Analytics\Enums\MetricKey $key): ?MetricValue
    {
        return $this->metrics[$key->value] ?? null;
    }

    public function delta(\App\Domain\Analytics\Enums\MetricKey $key): ?MetricValue
    {
        return $this->deltaVsPrior[$key->value] ?? null;
    }
}
