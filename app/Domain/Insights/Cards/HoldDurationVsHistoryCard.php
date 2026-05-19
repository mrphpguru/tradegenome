<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\Enums\CardKey;

/**
 * Compares this execution's hold-minutes against the trader's median
 * hold for the same strategy + symbol over the baseline period.
 *
 * Median (not mean) baseline because one outlier hold can drag the
 * mean wildly while median stays representative.
 */
final readonly class HoldDurationVsHistoryCard extends InsightCard
{
    public function __construct(
        string $title,
        string $observation,
        BaselineDescriptor $baseline,
        bool $sufficientSample,
        int $minSampleSize,
        public MetricValue $thisMinutes,
        public MetricValue $baselineMedianMinutes,
    ) {
        parent::__construct(
            key:              CardKey::HoldDurationVsHistory,
            title:            $title,
            observation:      $observation,
            baseline:         $baseline,
            sufficientSample: $sufficientSample,
            minSampleSize:    $minSampleSize,
        );
    }
}
