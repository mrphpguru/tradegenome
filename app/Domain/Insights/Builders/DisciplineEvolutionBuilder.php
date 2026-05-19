<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Insights\Cards\DisciplineEvolutionCard;
use App\Domain\Insights\Cards\InsightCard;
use App\Domain\Insights\DTOs\VersionDataPoint;
use App\Domain\Strategy\Models\Strategy;

/**
 * Builds the strategy-level DisciplineEvolutionCard.
 *
 * Per-version sample size on this card is the count of REVIEWED
 * executions, not all executions — discipline_score lives on review
 * versions, so unreviewed trades don't contribute.
 */
final class DisciplineEvolutionBuilder
{
    public const MIN_SAMPLE_SIZE = 3;

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly StrategyBaselineFactory $baselineFactory,
    ) {
    }

    public function build(Strategy $strategy): ?InsightCard
    {
        $baselineRaw = $this->baselineFactory->forStrategy($strategy, 0);
        $report = $this->analytics->strategyEvolution($baselineRaw->period, $baselineRaw->scope);

        if (count($report->rows) < 2) {
            return null;
        }

        $points = [];
        foreach ($report->rows as $row) {
            $discipline = $row->metric(MetricKey::AverageDisciplineScore);
            if ($discipline === null) {
                continue;
            }
            $points[] = new VersionDataPoint(
                versionNumber: $row->versionNumber,
                label:         $row->label,
                // sample size here is the reviewed-execution count from the metric itself
                sampleSize:    $discipline->sampleSize,
                value:         $discipline,
            );
        }

        $sufficientPoints = array_values(array_filter(
            $points,
            fn (VersionDataPoint $p) => $p->sampleSize >= self::MIN_SAMPLE_SIZE,
        ));

        $totalSamples = array_sum(array_map(fn ($p) => $p->sampleSize, $points));
        $baseline = $this->baselineFactory->forStrategy($strategy, $totalSamples);
        $sufficient = count($sufficientPoints) >= 2;

        return new DisciplineEvolutionCard(
            title:            'Discipline across versions',
            observation:      $this->compose($sufficientPoints, $sufficient),
            baseline:         $baseline,
            sufficientSample: $sufficient,
            minSampleSize:    self::MIN_SAMPLE_SIZE,
            versionPoints:    $points,
        );
    }

    /**
     * @param  list<VersionDataPoint>  $sufficient
     */
    private function compose(array $sufficient, bool $isSufficient): string
    {
        if (! $isSufficient) {
            return 'Not enough data yet — need at least 2 versions with '
                .self::MIN_SAMPLE_SIZE
                .'+ reviewed trades each to compare discipline across versions.';
        }

        $segments = array_map(
            fn (VersionDataPoint $p) => $p->value->value.' in '.$p->label.' (n='.$p->sampleSize.')',
            $sufficient,
        );

        return 'Average discipline (out of 5): '.implode(' → ', $segments).'.';
    }
}
