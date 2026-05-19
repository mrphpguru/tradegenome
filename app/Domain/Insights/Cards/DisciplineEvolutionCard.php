<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\DTOs\VersionDataPoint;
use App\Domain\Insights\Enums\CardKey;

/**
 * Narrates how the trader's self-reported discipline score moved
 * across strategy versions.
 *
 * Only versions whose executions have submitted reviews contribute —
 * unreviewed trades don't have a discipline score to average.
 */
final readonly class DisciplineEvolutionCard extends InsightCard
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
    ) {
        parent::__construct(
            key:              CardKey::DisciplineEvolution,
            title:            $title,
            observation:      $observation,
            baseline:         $baseline,
            sufficientSample: $sufficientSample,
            minSampleSize:    $minSampleSize,
        );
    }
}
