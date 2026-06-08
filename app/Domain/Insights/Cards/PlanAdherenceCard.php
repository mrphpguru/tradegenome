<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\Enums\CardKey;

/**
 * Plan-discipline card: two ratios surfacing whether the trader is
 * writing plans up-front and, when they review, whether they marked
 * the trade as having followed that plan.
 *
 * Framing rule (load-bearing): this card describes PLANNING and
 * REFLECTION ACTIVITY, never the trader's character. No "disciplined",
 * "consistent", "habit" — those words turn discipline numbers into
 * trait judgments. The forbidden-vocabulary guard enforces this.
 */
final readonly class PlanAdherenceCard extends InsightCard
{
    public function __construct(
        string $title,
        string $observation,
        BaselineDescriptor $baseline,
        bool $sufficientSample,
        int $minSampleSize,
        public MetricValue $subjectiveAdherence,
        public MetricValue $planCapture,
        public int $closedSampleSize,
        public int $reviewedSampleSize,
    ) {
        parent::__construct(
            key:              CardKey::PlanAdherence,
            title:            $title,
            observation:      $observation,
            baseline:         $baseline,
            sufficientSample: $sufficientSample,
            minSampleSize:    $minSampleSize,
        );
    }
}
