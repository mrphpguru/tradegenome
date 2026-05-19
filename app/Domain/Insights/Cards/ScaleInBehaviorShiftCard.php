<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\DTOs\VersionDataPoint;
use App\Domain\Insights\Enums\CardKey;

/**
 * Narrates how the trader's scale-in frequency (legs per execution)
 * moved across strategy versions.
 *
 * Behavior shifts across versions are powerful trader feedback — they
 * surface whether a rule edit actually changed execution behavior or
 * just rule wording.
 */
final readonly class ScaleInBehaviorShiftCard extends InsightCard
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
            key:              CardKey::ScaleInBehaviorShift,
            title:            $title,
            observation:      $observation,
            baseline:         $baseline,
            sufficientSample: $sufficientSample,
            minSampleSize:    $minSampleSize,
        );
    }
}
