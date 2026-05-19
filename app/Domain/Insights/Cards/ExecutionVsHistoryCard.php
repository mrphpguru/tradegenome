<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\Enums\CardKey;

/**
 * Compares this execution's realized P&L against the trader's baseline
 * expectancy for the same strategy + symbol over the baseline period.
 *
 * Answers the trader's reflection question: "How did this trade compare
 * to my usual outcomes on this strategy/symbol?"
 */
final readonly class ExecutionVsHistoryCard extends InsightCard
{
    public function __construct(
        string $title,
        string $observation,
        BaselineDescriptor $baseline,
        bool $sufficientSample,
        int $minSampleSize,
        public MetricValue $thisPnl,
        public MetricValue $baselineExpectancy,
    ) {
        parent::__construct(
            key:              CardKey::ExecutionVsHistory,
            title:            $title,
            observation:      $observation,
            baseline:         $baseline,
            sufficientSample: $sufficientSample,
            minSampleSize:    $minSampleSize,
        );
    }
}
