<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\DTOs\VersionDataPoint;
use App\Domain\Insights\Enums\CardKey;

/**
 * Narrates how expectancy moved across strategy versions.
 *
 * Cohort-of-cohorts comparison: each version's expectancy treated as
 * its own data point. NOT a time-series projection — just the
 * trader's actual outcome per version edit.
 */
final readonly class ExpectancyEvolutionCard extends InsightCard
{
    /**
     * @param  list<VersionDataPoint>  $versionPoints
     */
    public function __construct(
        string $title,
        string $observation,
        BaselineDescriptor $baseline,
        bool $sufficientSample,
        int $minSampleSize,
        public array $versionPoints,
        public ?MetricValue $netChange,
    ) {
        parent::__construct(
            key:              CardKey::ExpectancyEvolution,
            title:            $title,
            observation:      $observation,
            baseline:         $baseline,
            sufficientSample: $sufficientSample,
            minSampleSize:    $minSampleSize,
        );
    }
}
