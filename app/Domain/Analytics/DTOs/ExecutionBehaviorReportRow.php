<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Analytics\Enums\MetricKey;

/**
 * One row in an ExecutionBehaviorReportResult.
 *
 * `description` is intentionally descriptive only — what the number
 * measures, never what it means. Interpretation belongs to a later
 * (AI or coaching) layer, not to this report contract.
 */
final readonly class ExecutionBehaviorReportRow
{
    public function __construct(
        public MetricKey $key,
        public string $label,
        public MetricValue $value,
        public ?string $description = null,
    ) {
    }
}
