<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Analytics\Enums\CognitionDimension;

/**
 * One row in a CognitionMismatchReportResult.
 *
 * Each row is a single named cohort comparison: the matching cohort
 * against its complement among the REVIEWED executions only. Unreviewed
 * executions are excluded from both sides — they have no cognition.
 *
 * `sufficientSample` follows the same suppression discipline as
 * SignalCorrelationReport: false → renderers must suppress the delta.
 *
 * `description` is descriptive and non-causal; the test guard scans for
 * forbidden interpretive vocabulary.
 */
final readonly class CognitionMismatchReportRow
{
    public function __construct(
        public CognitionDimension $dimension,
        public string $bucketKey,
        public string $label,
        public CohortReport $cohort,
        public bool $sufficientSample,
        public string $description,
    ) {
    }
}
