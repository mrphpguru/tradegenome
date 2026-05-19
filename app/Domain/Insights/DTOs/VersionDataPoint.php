<?php

namespace App\Domain\Insights\DTOs;

use App\Domain\Analytics\DTOs\MetricValue;

/**
 * One data point on a strategy-evolution card — pairs a strategy
 * version with its computed metric value and per-version sample size.
 *
 * Lives in the Insights DTO bucket because it's only used for rendering
 * evolution cards. If multiple evolution dimensions need to coexist on
 * one chart later (AN-3), this shape will be extracted into a more
 * general value object.
 */
final readonly class VersionDataPoint
{
    public function __construct(
        public int $versionNumber,
        public string $label,        // 'v1', 'v2', ...
        public int $sampleSize,
        public MetricValue $value,
    ) {
    }
}
