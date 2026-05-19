<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Insights\Cards\InsightCard;
use App\Domain\Insights\Cards\ScaleInBehaviorShiftCard;
use App\Domain\Insights\DTOs\VersionDataPoint;
use App\Domain\Strategy\Models\Strategy;

/**
 * Builds the strategy-level ScaleInBehaviorShiftCard — average scale-in
 * legs per execution across versions.
 *
 * This is the seed of the broader BehaviorShift card family. Other
 * leg-kind frequencies (partial exits, stops, hedges) can be added as
 * separate cards in AN-3 if traders find scale-in evolution useful.
 */
final class ScaleInBehaviorShiftBuilder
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
            $scaleIn = $row->metric(MetricKey::ScaleInFrequency);
            if ($scaleIn === null) {
                continue;
            }
            $points[] = new VersionDataPoint(
                versionNumber: $row->versionNumber,
                label:         $row->label,
                sampleSize:    $row->sampleSize,
                value:         $scaleIn,
            );
        }

        $sufficientPoints = array_values(array_filter(
            $points,
            fn (VersionDataPoint $p) => $p->sampleSize >= self::MIN_SAMPLE_SIZE,
        ));

        $totalSamples = array_sum(array_map(fn ($p) => $p->sampleSize, $points));
        $baseline = $this->baselineFactory->forStrategy($strategy, $totalSamples);
        $sufficient = count($sufficientPoints) >= 2;

        return new ScaleInBehaviorShiftCard(
            title:            'Scale-in cadence across versions',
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
                .'+ trades each to compare scale-in cadence across versions.';
        }

        $segments = array_map(
            fn (VersionDataPoint $p) => $p->value->value.' per trade in '.$p->label.' (n='.$p->sampleSize.')',
            $sufficient,
        );

        return 'Average scale-in legs: '.implode(' → ', $segments).'.';
    }
}
