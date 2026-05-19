<?php

namespace App\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\CognitionMismatchReportResult;
use App\Domain\Analytics\DTOs\CognitionMismatchReportRow;
use App\Domain\Analytics\DTOs\CohortReport;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\CognitionDimension;
use App\Domain\Analytics\Metrics\AverageR;
use App\Domain\Analytics\Metrics\CohortAnalyzer;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use App\Domain\Analytics\Metrics\Expectancy;
use App\Domain\Analytics\Metrics\TradeCount;
use App\Domain\Analytics\Metrics\WinRate;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Enums\ReviewEmotion;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;

/**
 * Category 3 report (docs/task.md): cohort splits comparing closed
 * executions by their trader-supplied cognition (review version) and by
 * cross-source perception-vs-behavior mismatches.
 *
 * Four dimensions:
 *   1. FollowedPlan     — value buckets: yes / partially / no / not_applicable
 *   2. DominantEmotion  — value buckets: every ReviewEmotion that appears
 *   3. ConfidenceBefore — value buckets: integer 1..5 that appear
 *   4. PerceptionMismatch — fixed named cohorts that cross cognition × signal
 *
 * Only REVIEWED executions (with a current review version) participate
 * in any cohort split. Unreviewed executions are excluded from both sides
 * — they have no cognition to correlate, and contaminating the complement
 * would silently bias every delta downward.
 *
 * Descriptive, non-causal, sample-size-aware. NEVER asserts causation.
 */
final class CognitionMismatchReport
{
    /**
     * Suppression threshold (matches SignalCorrelationReport). Cohorts
     * smaller than this on either side are flagged insufficientSample so
     * renderers can hide the delta.
     */
    public const MIN_SAMPLE_SIZE = 3;

    /** @var list<ExecutionMetric> */
    private readonly array $metrics;

    public function __construct(
        private readonly ClosedExecutionsInPeriod $query,
        private readonly CohortAnalyzer $analyzer,
    ) {
        $this->metrics = [
            new TradeCount,
            new WinRate,
            new Expectancy,
            new AverageR,
        ];
    }

    public function build(Period $period, Scope $scope): CognitionMismatchReportResult
    {
        $executions = $this->query->run($period, $scope);

        $reviewed = $executions->filter(
            fn (StrategyExecution $e) => $e->executionReview?->currentVersion !== null,
        )->values();

        $rows = [
            ...$this->buildFollowedPlanRows($reviewed, $period, $scope),
            ...$this->buildDominantEmotionRows($reviewed, $period, $scope),
            ...$this->buildConfidenceBeforeRows($reviewed, $period, $scope),
            ...$this->buildPerceptionMismatchRows($reviewed, $period, $scope),
        ];

        return new CognitionMismatchReportResult(
            period:             $period,
            scope:              $scope,
            dataAsOf:           $this->dataAsOfFor($executions),
            sampleSize:         $executions->count(),
            reviewedSampleSize: $reviewed->count(),
            minSampleSize:      self::MIN_SAMPLE_SIZE,
            rows:               $rows,
        );
    }

    /**
     * @param  Collection<int, StrategyExecution>  $reviewed
     * @return list<CognitionMismatchReportRow>
     */
    private function buildFollowedPlanRows(Collection $reviewed, Period $period, Scope $scope): array
    {
        $present = $this->presentValues(
            $reviewed,
            fn (StrategyExecution $e) => $e->executionReview->currentVersion->followed_plan?->value,
        );

        $rows = [];
        foreach (PlanAdherenceAnswer::cases() as $case) {
            if (! in_array($case->value, $present, true)) {
                continue;
            }

            $label = $case->value === 'not_applicable' ? 'not applicable' : $case->value;

            $rows[] = $this->buildRow(
                dimension:   CognitionDimension::FollowedPlan,
                bucketKey:   $case->value,
                label:       "Plan adherence: {$label}",
                description: "Reviewed executions where the trader marked plan adherence as '{$label}', compared to other reviewed executions in the period.",
                base:        $reviewed,
                predicate:   fn (StrategyExecution $e) => $e->executionReview->currentVersion->followed_plan === $case,
                period:      $period,
                scope:       $scope,
            );
        }

        return $rows;
    }

    /**
     * @param  Collection<int, StrategyExecution>  $reviewed
     * @return list<CognitionMismatchReportRow>
     */
    private function buildDominantEmotionRows(Collection $reviewed, Period $period, Scope $scope): array
    {
        $present = $this->presentValues(
            $reviewed,
            fn (StrategyExecution $e) => $e->executionReview->currentVersion->dominant_emotion?->value,
        );

        $rows = [];
        foreach (ReviewEmotion::cases() as $case) {
            if (! in_array($case->value, $present, true)) {
                continue;
            }

            $rows[] = $this->buildRow(
                dimension:   CognitionDimension::DominantEmotion,
                bucketKey:   $case->value,
                label:       "Dominant emotion: {$case->value}",
                description: "Reviewed executions where the trader recorded a dominant emotion of {$case->value}, compared to other reviewed executions in the period.",
                base:        $reviewed,
                predicate:   fn (StrategyExecution $e) => $e->executionReview->currentVersion->dominant_emotion === $case,
                period:      $period,
                scope:       $scope,
            );
        }

        return $rows;
    }

    /**
     * @param  Collection<int, StrategyExecution>  $reviewed
     * @return list<CognitionMismatchReportRow>
     */
    private function buildConfidenceBeforeRows(Collection $reviewed, Period $period, Scope $scope): array
    {
        // presentValues stores its results as array keys; PHP auto-converts
        // numeric-string keys to int. So $present here is a list of ints,
        // not strings. Compare as int and convert to string only for the
        // bucketKey label.
        $present = $this->presentValues(
            $reviewed,
            fn (StrategyExecution $e) => $e->executionReview->currentVersion->confidence_before_trade !== null
                ? (string) $e->executionReview->currentVersion->confidence_before_trade
                : null,
        );

        $rows = [];
        for ($n = 1; $n <= 5; $n++) {
            if (! in_array($n, $present, true)) {
                continue;
            }

            $rows[] = $this->buildRow(
                dimension:   CognitionDimension::ConfidenceBefore,
                bucketKey:   (string) $n,
                label:       "Confidence before: {$n}/5",
                description: "Reviewed executions where the trader rated pre-trade confidence as {$n}/5, compared to other reviewed executions in the period.",
                base:        $reviewed,
                predicate:   fn (StrategyExecution $e) => $e->executionReview->currentVersion->confidence_before_trade === $n,
                period:      $period,
                scope:       $scope,
            );
        }

        return $rows;
    }

    /**
     * Cross-source perception mismatches — cognition × observed behavior.
     * These are deliberately named cohorts: each one targets a specific
     * gap between what the trader reported and what the lifecycle observed.
     *
     * Always emitted, even at sample size 0 — absence of mismatches is
     * itself meaningful information for the trader.
     *
     * @param  Collection<int, StrategyExecution>  $reviewed
     * @return list<CognitionMismatchReportRow>
     */
    private function buildPerceptionMismatchRows(Collection $reviewed, Period $period, Scope $scope): array
    {
        return [
            $this->buildRow(
                dimension:   CognitionDimension::PerceptionMismatch,
                bucketKey:   'confident_emotion_but_loss',
                label:       'Felt calm/confident but the trade lost',
                description: "Reviewed executions where dominant emotion was calm or confident but realized P&L was negative, compared to other reviewed executions in the period.",
                base:        $reviewed,
                predicate:   function (StrategyExecution $e): bool {
                    $emotion = $e->executionReview->currentVersion->dominant_emotion;
                    $pnl     = $e->realized_pnl !== null ? (string) $e->realized_pnl : null;

                    return in_array($emotion, [ReviewEmotion::Calm, ReviewEmotion::Confident], true)
                        && $pnl !== null
                        && bccomp($pnl, '0', 8) < 0;
                },
                period:      $period,
                scope:       $scope,
            ),

            $this->buildRow(
                dimension:   CognitionDimension::PerceptionMismatch,
                bucketKey:   'said_followed_plan_but_averaged_loser_signal',
                label:       "Said 'followed plan' but averaged_loser signal fired",
                description: "Reviewed executions where the trader marked plan adherence as 'yes' but an averaged_loser behavioral signal was detected, compared to other reviewed executions in the period.",
                base:        $reviewed,
                predicate:   function (StrategyExecution $e): bool {
                    $adherence = $e->executionReview->currentVersion->followed_plan;
                    if ($adherence !== PlanAdherenceAnswer::Yes) {
                        return false;
                    }

                    return $this->hasActiveSignalOfType($e, BehavioralSignalType::AveragedLoser);
                },
                period:      $period,
                scope:       $scope,
            ),

            $this->buildRow(
                dimension:   CognitionDimension::PerceptionMismatch,
                bucketKey:   'high_discipline_but_oversized_signal',
                label:       'Rated discipline ≥4/5 but oversized_position signal fired',
                description: "Reviewed executions where the trader rated discipline at 4 or above but an oversized_position behavioral signal was detected, compared to other reviewed executions in the period.",
                base:        $reviewed,
                predicate:   function (StrategyExecution $e): bool {
                    $discipline = $e->executionReview->currentVersion->discipline_score;
                    if ($discipline === null || $discipline < 4) {
                        return false;
                    }

                    return $this->hasActiveSignalOfType($e, BehavioralSignalType::OversizedPosition);
                },
                period:      $period,
                scope:       $scope,
            ),
        ];
    }

    /**
     * @param  Collection<int, StrategyExecution>  $base
     * @param  Closure(StrategyExecution): bool  $predicate
     */
    private function buildRow(
        CognitionDimension $dimension,
        string $bucketKey,
        string $label,
        string $description,
        Collection $base,
        Closure $predicate,
        Period $period,
        Scope $scope,
    ): CognitionMismatchReportRow {
        $cohort = $this->analyzer->analyze(
            closedExecutions: $base,
            predicate:        $predicate,
            metrics:          $this->metrics,
            name:             $dimension->value.'_'.$bucketKey,
            matchingLabel:    $label,
            complementLabel:  'other reviewed executions',
            period:           $period,
            scope:            $scope,
        );

        return new CognitionMismatchReportRow(
            dimension:        $dimension,
            bucketKey:        $bucketKey,
            label:            $label,
            cohort:           $cohort,
            sufficientSample: $this->isSufficient($cohort),
            description:      $description,
        );
    }

    /**
     * @param  Collection<int, StrategyExecution>  $reviewed
     * @param  Closure(StrategyExecution): ?string  $extractor
     * @return list<string>
     */
    private function presentValues(Collection $reviewed, Closure $extractor): array
    {
        $present = [];
        foreach ($reviewed as $exec) {
            $value = $extractor($exec);
            if ($value !== null) {
                $present[$value] = true;
            }
        }

        return array_keys($present);
    }

    private function hasActiveSignalOfType(StrategyExecution $exec, BehavioralSignalType $type): bool
    {
        foreach ($exec->behavioralSignals as $signal) {
            if ($signal->type !== $type) {
                continue;
            }
            if ($signal->status === BehavioralSignalStatus::Rejected
                || $signal->status === BehavioralSignalStatus::Superseded) {
                continue;
            }

            return true;
        }

        return false;
    }

    private function isSufficient(CohortReport $cohort): bool
    {
        return $cohort->matching->sampleSize   >= self::MIN_SAMPLE_SIZE
            && $cohort->complement->sampleSize >= self::MIN_SAMPLE_SIZE;
    }

    /**
     * @param  Collection<int, StrategyExecution>  $executions
     */
    private function dataAsOfFor(Collection $executions): CarbonImmutable
    {
        $maxTs = $executions
            ->map(fn (StrategyExecution $e) => $e->updated_at?->getTimestamp() ?? 0)
            ->max() ?? 0;

        return CarbonImmutable::createFromTimestamp($maxTs ?: time());
    }
}
