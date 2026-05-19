<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Analytics\Enums\MetricKey;

/**
 * One side of a cohort comparison: a labelled subset with its computed
 * metric values. CohortReport bundles two of these (matching + complement)
 * plus a delta.
 */
final readonly class CohortReportRow
{
    /**
     * @param  array<value-of<MetricKey>, MetricValue>  $metrics
     */
    public function __construct(
        public string $label,
        public int $sampleSize,
        public array $metrics,
    ) {
    }

    public function metric(MetricKey $key): ?MetricValue
    {
        return $this->metrics[$key->value] ?? null;
    }
}
