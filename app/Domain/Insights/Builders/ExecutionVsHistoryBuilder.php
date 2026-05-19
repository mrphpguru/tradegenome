<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Insights\Cards\ExecutionVsHistoryCard;
use App\Domain\Insights\Cards\InsightCard;

/**
 * Builds the ExecutionVsHistoryCard for one closed execution.
 *
 * Returns null only if the execution lacks the data needed to construct
 * even an insufficient-sample card (e.g. no realized P&L recorded).
 * Insufficient baseline samples DO produce a card — it shows
 * "Not enough data yet" rather than vanishing.
 */
final class ExecutionVsHistoryBuilder
{
    public const MIN_SAMPLE_SIZE = 3;

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly BaselineFactory $baselineFactory,
    ) {
    }

    public function build(StrategyExecution $execution): ?InsightCard
    {
        if ($execution->realized_pnl === null) {
            return null;
        }

        $thisPnl = new MetricValue(
            value:      (string) $execution->realized_pnl,
            sampleSize: 1,
            unit:       'inr',
        );

        $baselineRaw = $this->baselineFactory->forExecution($execution, 0);
        $outcome = $this->analytics->outcomeBaseline($baselineRaw->period, $baselineRaw->scope);

        $baseline = $this->baselineFactory->forExecution($execution, $outcome->sampleSize);
        $sufficient = $outcome->sampleSize >= self::MIN_SAMPLE_SIZE;

        return new ExecutionVsHistoryCard(
            title:              'Trade outcome vs your baseline',
            observation:        $this->compose($thisPnl, $outcome->expectancy, $baseline, $sufficient),
            baseline:           $baseline,
            sufficientSample:   $sufficient,
            minSampleSize:      self::MIN_SAMPLE_SIZE,
            thisPnl:            $thisPnl,
            baselineExpectancy: $outcome->expectancy,
        );
    }

    private function compose(
        MetricValue $thisPnl,
        MetricValue $expectancy,
        \App\Domain\Insights\DTOs\BaselineDescriptor $baseline,
        bool $sufficient,
    ): string {
        if (! $sufficient) {
            return "Not enough data yet — baseline n={$baseline->sampleSize}, need ".self::MIN_SAMPLE_SIZE
                .'. Close more trades on this strategy & symbol to unlock this comparison.';
        }

        return 'P&L was '.$this->signed($thisPnl->value)
            .' vs your '.$this->signed($expectancy->value).' expectancy for '
            .$baseline->label.' (n='.$baseline->sampleSize.').';
    }

    /**
     * Format a decimal string with a leading sign and trimmed trailing
     * zeros for readable trader-facing observations. "+200.00000000"
     * becomes "+200"; "-50.50000000" becomes "-50.5".
     */
    private function signed(string $value): string
    {
        $trimmed = str_contains($value, '.')
            ? (rtrim(rtrim($value, '0'), '.') ?: '0')
            : $value;

        $cmp = bccomp($trimmed, '0', 8);
        $prefix = $cmp > 0 ? '+' : '';

        return $prefix.$trimmed;
    }
}
