<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Insights\Cards\ExpectancyEvolutionCard;
use App\Domain\Insights\Cards\InsightCard;
use App\Domain\Insights\DTOs\VersionDataPoint;
use App\Domain\Strategy\Models\Strategy;

/**
 * Builds the strategy-level ExpectancyEvolutionCard.
 *
 * Returns null when there's nothing to evolve:
 *   - 0 versions in the period → no card
 *   - 1 version in the period → no card (no evolution to narrate;
 *     the strategy show page already lists that single version elsewhere)
 *
 * Otherwise renders a card. Versions whose sample size is below
 * MIN_SAMPLE_SIZE are omitted from the narrative but the card may still
 * appear with `sufficientSample = false` if fewer than 2 versions clear
 * the threshold.
 */
final class ExpectancyEvolutionBuilder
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
            $expectancy = $row->metric(MetricKey::Expectancy);
            if ($expectancy === null) {
                continue;
            }
            $points[] = new VersionDataPoint(
                versionNumber: $row->versionNumber,
                label:         $row->label,
                sampleSize:    $row->sampleSize,
                value:         $expectancy,
            );
        }

        $sufficientPoints = array_values(array_filter(
            $points,
            fn (VersionDataPoint $p) => $p->sampleSize >= self::MIN_SAMPLE_SIZE,
        ));

        $totalSamples = array_sum(array_map(fn ($p) => $p->sampleSize, $points));
        $baseline = $this->baselineFactory->forStrategy($strategy, $totalSamples);
        $sufficient = count($sufficientPoints) >= 2;

        return new ExpectancyEvolutionCard(
            title:            'Expectancy across versions',
            observation:      $this->compose($sufficientPoints, $sufficient),
            baseline:         $baseline,
            sufficientSample: $sufficient,
            minSampleSize:    self::MIN_SAMPLE_SIZE,
            versionPoints:    $points,
            netChange:        $sufficient ? $this->netChange($sufficientPoints) : null,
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
                .'+ trades each to compare expectancy across versions.';
        }

        $segments = array_map(
            fn (VersionDataPoint $p) => $this->signed($p->value->value).' in '.$p->label.' (n='.$p->sampleSize.')',
            $sufficient,
        );

        $first = $sufficient[0];
        $last  = $sufficient[count($sufficient) - 1];
        $net   = $this->netChange($sufficient);

        return 'Expectancy: '.implode(' → ', $segments)
            .'. Net change '.$this->signed($net->value).' from '.$first->label.' to '.$last->label.'.';
    }

    /**
     * @param  list<VersionDataPoint>  $points
     */
    private function netChange(array $points): MetricValue
    {
        $first = $points[0]->value->value;
        $last  = $points[count($points) - 1]->value->value;
        $delta = bcsub($last, $first, 2);

        return new MetricValue(
            value:      $delta,
            sampleSize: min($points[0]->sampleSize, $points[count($points) - 1]->sampleSize),
            unit:       'inr',
        );
    }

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
