<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Insights\Cards\FormErgonomicsCard;
use App\Domain\Insights\Cards\InsightCard;
use App\Models\User;

/**
 * Builds the FormErgonomicsCard from the workflow-friction report's
 * action-failure rate.
 *
 * This card is about the FORMS, not the trader. A high failure rate
 * means the UI is creating friction (likely fixable on our end). The
 * wording attributes failure to the form, never to the trader.
 */
final class FormErgonomicsBuilder
{
    public const MIN_SAMPLE_SIZE = 5;

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly WorkflowBaselineFactory $baselineFactory,
    ) {
    }

    public function build(User $user): InsightCard
    {
        $baselineRaw = $this->baselineFactory->forUser($user, 0);
        $friction = $this->analytics->workflowFriction($baselineRaw->period, $baselineRaw->scope);

        $row = $friction->row(MetricKey::ActionFailureRate);
        $rate = $row?->value;

        $attempts = $rate?->sampleSize ?? 0;
        $sufficient = $attempts >= self::MIN_SAMPLE_SIZE;
        $baseline = $this->baselineFactory->forUser($user, $attempts);

        return new FormErgonomicsCard(
            title:            'Form ergonomics',
            observation:      $this->compose($rate?->value, $attempts, $sufficient),
            baseline:         $baseline,
            sufficientSample: $sufficient,
            minSampleSize:    self::MIN_SAMPLE_SIZE,
            failureRate:      $rate ?? \App\Domain\Analytics\DTOs\MetricValue::empty('pct'),
        );
    }

    private function compose(?string $rateValue, int $attempts, bool $sufficient): string
    {
        if (! $sufficient) {
            return 'Not enough data yet — need at least '
                .self::MIN_SAMPLE_SIZE
                .' form attempts in the last 7 days. Currently n='.$attempts.'.';
        }

        // rateValue is a decimal in [0, 1] like "0.0357" → render as percentage
        $pct = bcmul((string) $rateValue, '100', 2);
        $pct = $this->trimZeros($pct);

        if ($rateValue === '0' || $rateValue === '0.0000') {
            return 'No form action failures in the last 7 days (n='.$attempts.' attempts).';
        }

        return $pct.'% of form actions did not complete on first attempt '
            .'(n='.$attempts.' attempts, last 7 days).';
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
