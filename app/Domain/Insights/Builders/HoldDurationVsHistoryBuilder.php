<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Insights\Cards\HoldDurationVsHistoryCard;
use App\Domain\Insights\Cards\InsightCard;

/**
 * Builds the HoldDurationVsHistoryCard for one closed execution.
 *
 * Skips entirely when opened_at or closed_at is missing — the duration
 * is undefined and there's no useful card to render.
 */
final class HoldDurationVsHistoryBuilder
{
    public const MIN_SAMPLE_SIZE = 3;

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly BaselineFactory $baselineFactory,
    ) {
    }

    public function build(StrategyExecution $execution): ?InsightCard
    {
        if ($execution->opened_at === null || $execution->closed_at === null) {
            return null;
        }

        $thisMinutesValue = $execution->closed_at->diffInMinutes($execution->opened_at, absolute: true);
        $thisMinutes = new MetricValue(
            value:      number_format($thisMinutesValue, 1, '.', ''),
            sampleSize: 1,
            unit:       'minutes',
        );

        $baselineRaw = $this->baselineFactory->forExecution($execution, 0);
        $outcome = $this->analytics->outcomeBaseline($baselineRaw->period, $baselineRaw->scope);

        $baseline = $this->baselineFactory->forExecution($execution, $outcome->medianHoldMinutes->sampleSize);
        $sufficient = $outcome->medianHoldMinutes->sampleSize >= self::MIN_SAMPLE_SIZE;

        return new HoldDurationVsHistoryCard(
            title:                 'Hold duration vs your median',
            observation:           $this->compose($thisMinutes, $outcome->medianHoldMinutes, $baseline, $sufficient),
            baseline:              $baseline,
            sufficientSample:      $sufficient,
            minSampleSize:         self::MIN_SAMPLE_SIZE,
            thisMinutes:           $thisMinutes,
            baselineMedianMinutes: $outcome->medianHoldMinutes,
        );
    }

    private function compose(
        MetricValue $thisMinutes,
        MetricValue $medianMinutes,
        \App\Domain\Insights\DTOs\BaselineDescriptor $baseline,
        bool $sufficient,
    ): string {
        if (! $sufficient) {
            return "Not enough data yet — baseline n={$baseline->sampleSize}, need ".self::MIN_SAMPLE_SIZE
                .'. Close more trades on this strategy & symbol to unlock this comparison.';
        }

        // "Held 42 min vs your 18-min median for same strategy & symbol, last 90 days (n=14)."
        return 'Held '.$this->trimZeros($thisMinutes->value).' min'
            .' vs your '.$this->trimZeros($medianMinutes->value).'-min median'
            .' for '.$baseline->label.' (n='.$baseline->sampleSize.').';
    }

    private function trimZeros(string $decimal): string
    {
        if (! str_contains($decimal, '.')) {
            return $decimal;
        }
        $trimmed = rtrim(rtrim($decimal, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }
}
