<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\Enums\CardKey;

/**
 * Operational-rhythm card: how soon after closing a trade did reviews
 * typically arrive over the last 7 days.
 *
 * Framing rule (load-bearing): this card describes the trader's
 * REFLECTION RHYTHM, never their REFLECTION HABITS. The difference is
 * cognitive — habits are personal traits, rhythm is operational pace.
 * The wording test guard enforces this.
 */
final readonly class ReflectionRhythmCard extends InsightCard
{
    public function __construct(
        string $title,
        string $observation,
        BaselineDescriptor $baseline,
        bool $sufficientSample,
        int $minSampleSize,
        public MetricValue $medianMinutes,
    ) {
        parent::__construct(
            key:              CardKey::ReflectionRhythm,
            title:            $title,
            observation:      $observation,
            baseline:         $baseline,
            sufficientSample: $sufficientSample,
            minSampleSize:    $minSampleSize,
        );
    }
}
