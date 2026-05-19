<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\Enums\CardKey;

/**
 * Operational-rhythm card: fraction of form-action attempts that
 * produced an `execution.action_failed` workflow event over the last
 * 7 days.
 *
 * This is FORM ERGONOMICS data — high failure rates point at UI
 * friction, not trader competence. The wording emphasises the form,
 * not the trader.
 */
final readonly class FormErgonomicsCard extends InsightCard
{
    public function __construct(
        string $title,
        string $observation,
        BaselineDescriptor $baseline,
        bool $sufficientSample,
        int $minSampleSize,
        public MetricValue $failureRate,
    ) {
        parent::__construct(
            key:              CardKey::FormErgonomics,
            title:            $title,
            observation:      $observation,
            baseline:         $baseline,
            sufficientSample: $sufficientSample,
            minSampleSize:    $minSampleSize,
        );
    }
}
