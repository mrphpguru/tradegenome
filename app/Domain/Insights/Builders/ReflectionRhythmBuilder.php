<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Insights\Cards\InsightCard;
use App\Domain\Insights\Cards\ReflectionRhythmCard;
use App\Models\User;

/**
 * Builds the ReflectionRhythmCard from the workflow-friction report's
 * reflection-lag median.
 *
 * Sufficient sample = at least MIN_SAMPLE_SIZE close-then-journal
 * pairings in the last 7 days. Below that, the card renders with a
 * "Not enough data yet" observation — same suppression discipline as
 * every other surface.
 */
final class ReflectionRhythmBuilder
{
    public const MIN_SAMPLE_SIZE = 3;

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly WorkflowBaselineFactory $baselineFactory,
    ) {
    }

    public function build(User $user): InsightCard
    {
        $baselineRaw = $this->baselineFactory->forUser($user, 0);
        $friction = $this->analytics->workflowFriction($baselineRaw->period, $baselineRaw->scope);

        $row = $friction->row(MetricKey::ReflectionLagMedianMinutes);
        $median = $row?->value;

        $sampleSize = $median?->sampleSize ?? 0;
        $sufficient = $sampleSize >= self::MIN_SAMPLE_SIZE;
        $baseline = $this->baselineFactory->forUser($user, $sampleSize);

        return new ReflectionRhythmCard(
            title:            'Reflection rhythm',
            observation:      $this->compose($median?->value, $sampleSize, $sufficient),
            baseline:         $baseline,
            sufficientSample: $sufficient,
            minSampleSize:    self::MIN_SAMPLE_SIZE,
            medianMinutes:    $median ?? \App\Domain\Analytics\DTOs\MetricValue::empty('minutes'),
        );
    }

    private function compose(?string $medianValue, int $n, bool $sufficient): string
    {
        if (! $sufficient) {
            return 'Not enough data yet — need at least '
                .self::MIN_SAMPLE_SIZE
                .' close-and-journal pairings in the last 7 days. Currently n='.$n.'.';
        }

        $trimmed = $this->trimZeros((string) $medianValue);

        return 'Reviews usually arrived within '.$trimmed.' min of close '
            .'(median over '.$n.' reflections, last 7 days).';
    }

    private function trimZeros(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value;
        }
        $trimmed = rtrim(rtrim($value, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }
}
