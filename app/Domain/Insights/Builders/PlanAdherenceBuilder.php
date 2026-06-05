<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\DTOs\PlanAdherenceReportResult;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Insights\Cards\InsightCard;
use App\Domain\Insights\Cards\PlanAdherenceCard;
use App\Models\User;

/**
 * Builds the PlanAdherenceCard from the plan-adherence report.
 *
 * Sufficient-sample gate uses the REVIEWED count (>= MIN_REVIEWED_SAMPLE)
 * — the subjective adherence ratio is the headline figure and needs
 * enough reviewed trades to be readable. Plan capture rate uses the
 * looser closed-count threshold; when reviewed is sparse we surface
 * the insufficient-sample copy and still report the raw counts so the
 * trader sees activity rather than silence.
 */
final class PlanAdherenceBuilder
{
    public const MIN_REVIEWED_SAMPLE = 5;
    public const MIN_CLOSED_SAMPLE = 3;

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly PlanAdherenceBaselineFactory $baselineFactory,
    ) {
    }

    public function build(User $user): InsightCard
    {
        $baselineRaw = $this->baselineFactory->forUser($user, 0);
        $report = $this->analytics->planAdherence($baselineRaw->period, $baselineRaw->scope);

        $sufficient = $report->reviewedSampleSize >= self::MIN_REVIEWED_SAMPLE;
        // Baseline sampleSize tracks the gating denominator (reviewed count).
        $baseline = $this->baselineFactory->forUser($user, $report->reviewedSampleSize);

        return new PlanAdherenceCard(
            title:               'Plan adherence',
            observation:         $this->compose($report, $sufficient),
            baseline:            $baseline,
            sufficientSample:    $sufficient,
            minSampleSize:       self::MIN_REVIEWED_SAMPLE,
            subjectiveAdherence: $report->subjectiveAdherence,
            planCapture:         $report->planCapture,
            closedSampleSize:    $report->closedSampleSize,
            reviewedSampleSize:  $report->reviewedSampleSize,
        );
    }

    private function compose(PlanAdherenceReportResult $report, bool $sufficient): string
    {
        if (! $sufficient) {
            return 'Not enough reviewed trades yet — need at least '
                .self::MIN_REVIEWED_SAMPLE
                .' reviewed closed trades in the last '
                .PlanAdherenceBaselineFactory::BASELINE_DAYS
                .' days. Currently n='.$report->reviewedSampleSize
                .' reviewed of '.$report->closedSampleSize.' closed.';
        }

        $adherencePct = $this->asPercentInt($report->subjectiveAdherence->value);
        $capturePct   = $this->asPercentInt($report->planCapture->value);

        return 'Marked plan adherence as "yes" on '
            .$report->followedPlanYesCount.' of '.$report->reviewedSampleSize
            .' reviewed trades ('.$adherencePct.'%). '
            .'Pre-trade plan recorded on '
            .$report->planCapturedCount.' of '.$report->closedSampleSize
            .' closed trades ('.$capturePct.'%). Last '
            .PlanAdherenceBaselineFactory::BASELINE_DAYS.' days.';
    }

    private function asPercentInt(string $ratioValue): string
    {
        // bcmath ratio (0.xxxx) × 100, truncated to whole-percent integer.
        $pct = bcmul($ratioValue, '100', 0);

        return $pct === '' ? '0' : $pct;
    }
}
