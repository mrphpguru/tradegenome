<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\Enums\CardKey;

/**
 * One card per active behavioral signal on this execution. Compares
 * the trader's historical expectancy on trades WHERE that signal
 * fired vs trades where it didn't (same strategy + symbol scope,
 * baseline period).
 *
 * The card surfaces the cohort observation — never the implication.
 * "Your expectancy with averaged_loser was X vs Y without it" is fine;
 * "averaging losers hurts you" is not.
 */
final readonly class BehavioralSignalContextCard extends InsightCard
{
    public function __construct(
        string $title,
        string $observation,
        BaselineDescriptor $baseline,
        bool $sufficientSample,
        int $minSampleSize,
        public BehavioralSignalType $signalType,
        public MetricValue $expectancyWith,
        public MetricValue $expectancyWithout,
    ) {
        parent::__construct(
            key:              CardKey::BehavioralSignalContext,
            title:            $title,
            observation:      $observation,
            baseline:         $baseline,
            sufficientSample: $sufficientSample,
            minSampleSize:    $minSampleSize,
        );
    }
}
