<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Insights\Cards\EntryRhythmCard;
use App\Domain\Insights\Cards\InsightCard;
use App\Models\User;

/**
 * Builds the EntryRhythmCard from the workflow-friction report's
 * decision-hesitation median.
 *
 * Despite the underlying analytics metric being called "decision
 * hesitation," this card NEVER uses that word — "hesitation" implies
 * judgment. The card reports the rhythm between opening a trade and
 * acting on it; the trader interprets.
 */
final class EntryRhythmBuilder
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

        $row = $friction->row(MetricKey::DecisionHesitationMedianSeconds);
        $median = $row?->value;

        $sampleSize = $median?->sampleSize ?? 0;
        $sufficient = $sampleSize >= self::MIN_SAMPLE_SIZE;
        $baseline = $this->baselineFactory->forUser($user, $sampleSize);

        return new EntryRhythmCard(
            title:            'Entry rhythm',
            observation:      $this->compose($median?->value, $sampleSize, $sufficient),
            baseline:         $baseline,
            sufficientSample: $sufficient,
            minSampleSize:    self::MIN_SAMPLE_SIZE,
            medianSeconds:    $median ?? \App\Domain\Analytics\DTOs\MetricValue::empty('seconds'),
        );
    }

    private function compose(?string $medianValue, int $n, bool $sufficient): string
    {
        if (! $sufficient) {
            return 'Not enough data yet — need at least '
                .self::MIN_SAMPLE_SIZE
                .' open-then-action pairings in the last 7 days. Currently n='.$n.'.';
        }

        $trimmed = $this->trimZeros((string) $medianValue);

        return 'Median '.$trimmed.' seconds from open to first follow-up action '
            .'(n='.$n.' executions, last 7 days).';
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
