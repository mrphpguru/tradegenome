<?php

namespace App\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\ExecutionBehaviorReportResult;
use App\Domain\Analytics\DTOs\ExecutionBehaviorReportRow;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\AverageHoldDuration;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use App\Domain\Analytics\Metrics\HedgeUsageFrequency;
use App\Domain\Analytics\Metrics\LegKindFrequency;
use App\Domain\Analytics\Metrics\TradeCount;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Category 1 report (docs/task.md): purely descriptive execution-behavior
 * frequencies. NOT interpretive — no emotional conclusions, no coaching
 * language, no behavioral judgments. Those belong to a much later layer.
 *
 * Composes:
 *   - ClosedExecutionsInPeriod (retrieval)
 *   - TradeCount, LegKindFrequency×4, HedgeUsageFrequency, AverageHoldDuration (pure metrics)
 *
 * Returns a typed ExecutionBehaviorReportResult. No nested arrays, no
 * loose metric bags — the contract is a long-lived system interface.
 */
final class ExecutionBehaviorReport
{
    /** @var list<ExecutionMetric> */
    private readonly array $metrics;

    public function __construct(
        private readonly ClosedExecutionsInPeriod $query,
    ) {
        // Canonical metric pipeline for this report. Order is the order
        // rows appear in the result. Add new metrics by appending; renames
        // are breaking (they change row.key).
        $this->metrics = [
            new TradeCount,
            new LegKindFrequency(LegKind::ScaleIn,     MetricKey::ScaleInFrequency),
            new LegKindFrequency(LegKind::PartialExit, MetricKey::PartialExitFrequency),
            new LegKindFrequency(LegKind::Stop,        MetricKey::StopHitFrequency),
            new LegKindFrequency(LegKind::Target,      MetricKey::TargetHitFrequency),
            new HedgeUsageFrequency,
            new AverageHoldDuration,
        ];
    }

    public function build(Period $period, Scope $scope): ExecutionBehaviorReportResult
    {
        $executions = $this->query->run($period, $scope);

        $rows = [];
        foreach ($this->metrics as $metric) {
            $rows[] = new ExecutionBehaviorReportRow(
                key:         $metric->key(),
                label:       $metric->key()->label(),
                value:       $metric->calculate($executions),
                description: $this->descriptionFor($metric->key()),
            );
        }

        return new ExecutionBehaviorReportResult(
            period:     $period,
            scope:      $scope,
            dataAsOf:   $this->dataAsOfFor($executions),
            sampleSize: $executions->count(),
            rows:       $rows,
        );
    }

    /**
     * Strictly descriptive — describes what the number measures, never
     * what it implies about the trader. Audit additions for interpretive
     * drift.
     */
    private function descriptionFor(MetricKey $key): ?string
    {
        return match ($key) {
            MetricKey::TradeCount              => 'Total closed executions in the period.',
            MetricKey::ScaleInFrequency        => 'Average scale-in legs per closed execution.',
            MetricKey::PartialExitFrequency    => 'Average partial-exit legs per closed execution.',
            MetricKey::StopHitFrequency        => 'Average stop-hit legs per closed execution.',
            MetricKey::TargetHitFrequency      => 'Average target-hit legs per closed execution.',
            MetricKey::HedgeUsageFrequency     => 'Fraction of executions belonging to a multi-execution group in this period.',
            MetricKey::AverageHoldMinutes      => 'Average hold duration in minutes (opened_at → closed_at).',
            default                            => null,
        };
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
