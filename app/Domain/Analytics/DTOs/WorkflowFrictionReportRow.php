<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Analytics\Enums\MetricKey;

/**
 * One row in a WorkflowFrictionReportResult.
 *
 * Same shape as ExecutionBehaviorReportRow — descriptive labels only,
 * no interpretation. A renderer can format the value according to its
 * unit hint ('minutes', 'seconds', 'pct', 'count').
 */
final readonly class WorkflowFrictionReportRow
{
    public function __construct(
        public MetricKey $key,
        public string $label,
        public MetricValue $value,
        public string $description,
    ) {
    }
}
