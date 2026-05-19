<?php

namespace App\Domain\Analytics\DTOs;

/**
 * Generic envelope for a single computed metric.
 *
 * `value` is a decimal string (bcmath-friendly). Renderers format it
 * according to `unit`. `sampleSize` accompanies every value so the
 * caller can suppress noisy splits (see CohortAnalyzer minSampleSize).
 */
final readonly class MetricValue
{
    public function __construct(
        public string $value,
        public int $sampleSize,
        public ?string $unit = null, // 'pct' | 'r' | 'inr' | 'minutes' | 'seconds' | 'count' | null
    ) {
    }

    public static function empty(?string $unit = null): self
    {
        return new self('0', 0, $unit);
    }

    public function hasSamples(): bool
    {
        return $this->sampleSize > 0;
    }
}
