<?php

namespace App\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\DTOs\SignalCorrelationReportResult;
use App\Domain\Analytics\DTOs\SignalCorrelationReportRow;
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
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Category 2 report (docs/task.md): cohort splits comparing closed
 * executions with vs without each behavioral signal type that appears
 * in the dataset.
 *
 * Cohort-based, descriptive, sample-size-aware. NEVER causal. The
 * report never claims X causes Y — only that "executions containing X
 * showed Y in this cohort." Renderers must respect the sufficientSample
 * flag and suppress deltas below threshold.
 *
 * Signal types with zero presence in the result set are omitted — the
 * row would carry no information and would dominate the output.
 */
final class SignalCorrelationReport
{
    /**
     * Minimum cohort size on BOTH sides of a split before its delta is
     * considered presentable. Below this, the report still computes the
     * cohort (for programmatic access) but flags the row as insufficient
     * so the renderer can suppress the delta visually.
     *
     * 3 is deliberately conservative — at very small N every difference
     * looks dramatic, and dramatic-looking deltas at low N are exactly
     * what task.md says to suppress aggressively.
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

    public function build(Period $period, Scope $scope): SignalCorrelationReportResult
    {
        $executions = $this->query->run($period, $scope);

        $presentTypes = $this->signalTypesPresent($executions);

        $rows = [];
        foreach ($presentTypes as $signalType) {
            $label = $this->humanize($signalType);

            $cohort = $this->analyzer->analyze(
                closedExecutions: $executions,
                predicate:        fn (StrategyExecution $e) => $this->hasActiveSignalOfType($e, $signalType),
                metrics:          $this->metrics,
                name:             'signal_'.$signalType->value,
                matchingLabel:    "with {$label}",
                complementLabel:  "without {$label}",
                period:           $period,
                scope:            $scope,
            );

            $rows[] = new SignalCorrelationReportRow(
                signalType:       $signalType,
                label:            $label,
                cohort:           $cohort,
                sufficientSample: $this->isSufficient($cohort),
                description:      $this->descriptionFor($label),
            );
        }

        return new SignalCorrelationReportResult(
            period:        $period,
            scope:         $scope,
            dataAsOf:      $this->dataAsOfFor($executions),
            sampleSize:    $executions->count(),
            minSampleSize: self::MIN_SAMPLE_SIZE,
            rows:          $rows,
        );
    }

    /**
     * @param  Collection<int, StrategyExecution>  $executions
     * @return list<BehavioralSignalType>
     */
    private function signalTypesPresent(Collection $executions): array
    {
        $present = [];
        foreach ($executions as $exec) {
            foreach ($exec->behavioralSignals as $signal) {
                if ($this->isInactive($signal->status)) {
                    continue;
                }
                $present[$signal->type->value] = $signal->type;
            }
        }

        // Stable order by enum case order.
        $ordered = [];
        foreach (BehavioralSignalType::cases() as $case) {
            if (isset($present[$case->value])) {
                $ordered[] = $case;
            }
        }

        return $ordered;
    }

    private function hasActiveSignalOfType(StrategyExecution $exec, BehavioralSignalType $type): bool
    {
        foreach ($exec->behavioralSignals as $signal) {
            if ($signal->type === $type && ! $this->isInactive($signal->status)) {
                return true;
            }
        }

        return false;
    }

    private function isInactive(BehavioralSignalStatus $status): bool
    {
        return $status === BehavioralSignalStatus::Rejected
            || $status === BehavioralSignalStatus::Superseded;
    }

    private function isSufficient(\App\Domain\Analytics\DTOs\CohortReport $cohort): bool
    {
        return $cohort->matching->sampleSize   >= self::MIN_SAMPLE_SIZE
            && $cohort->complement->sampleSize >= self::MIN_SAMPLE_SIZE;
    }

    private function humanize(BehavioralSignalType $type): string
    {
        return str_replace('_', ' ', $type->value);
    }

    /**
     * Canonical phrasing template. Descriptive — describes the comparison
     * being made, never asserts causation. Audit additions against the
     * non-causal language test before merging.
     */
    private function descriptionFor(string $label): string
    {
        return "Closed executions where a {$label} signal was detected, compared to those without.";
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
