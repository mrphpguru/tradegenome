<?php

namespace App\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\DTOs\StrategyEvolutionReportResult;
use App\Domain\Analytics\DTOs\StrategyEvolutionReportRow;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\AverageDisciplineScore;
use App\Domain\Analytics\Metrics\AverageHoldDuration;
use App\Domain\Analytics\Metrics\AverageR;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use App\Domain\Analytics\Metrics\Expectancy;
use App\Domain\Analytics\Metrics\LegKindFrequency;
use App\Domain\Analytics\Metrics\MaxDrawdown;
use App\Domain\Analytics\Metrics\TradeCount;
use App\Domain\Analytics\Metrics\WinRate;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Category 4 report (docs/task.md): side-by-side per-version comparison
 * for a single strategy within the analysis period.
 *
 * Each strategy version that has at least one closed execution in the
 * period produces one row. Versions are ordered by version_number
 * ascending; each row carries a `deltaVsPrior` map computed against the
 * immediately previous row in the output.
 *
 * Period scopes the data window. A version's row only reflects its
 * activity inside that window — NOT its full lifetime activity. This
 * lets "did my edit help in May vs June" use the same machinery as
 * "v1 vs v2 expectancy ever."
 */
final class StrategyEvolutionReport
{
    public const MIN_SAMPLE_SIZE = 3;

    /** @var list<ExecutionMetric> */
    private readonly array $metrics;

    public function __construct(
        private readonly ClosedExecutionsInPeriod $query,
    ) {
        $this->metrics = [
            new TradeCount,
            new WinRate,
            new Expectancy,
            new AverageR,
            new MaxDrawdown,
            new AverageHoldDuration,
            new LegKindFrequency(LegKind::ScaleIn, MetricKey::ScaleInFrequency),
            new AverageDisciplineScore,
        ];
    }

    public function build(Period $period, Scope $scope): StrategyEvolutionReportResult
    {
        if ($scope->strategyId === null) {
            throw new InvalidArgumentException(
                'StrategyEvolutionReport requires Scope::strategyId to be set.',
            );
        }

        $strategy = Strategy::query()->find($scope->strategyId);
        if ($strategy === null) {
            throw new InvalidArgumentException(
                "Strategy id {$scope->strategyId} not found.",
            );
        }

        $executions = $this->query->run($period, $scope);
        $byVersion = $executions->groupBy('strategy_version_id');

        // Order version groups by their version_number (pulled from the
        // first execution in each group — strategyVersion is eager-loaded).
        $ordered = $byVersion
            ->map(fn (Collection $execs, $versionId) => [
                'versionId'      => (int) $versionId,
                'versionNumber'  => $execs->first()->strategyVersion->version_number,
                'effectiveFrom'  => $execs->first()->strategyVersion->effective_from
                    ? CarbonImmutable::instance($execs->first()->strategyVersion->effective_from)
                    : null,
                'executions'     => $execs->values(),
            ])
            ->sortBy('versionNumber')
            ->values();

        $rows = [];
        $priorMetrics = null;
        foreach ($ordered as $entry) {
            $rowMetrics = $this->computeMetrics($entry['executions']);
            $delta = $priorMetrics !== null ? $this->computeDelta($rowMetrics, $priorMetrics) : null;

            $rows[] = new StrategyEvolutionReportRow(
                versionId:     $entry['versionId'],
                versionNumber: $entry['versionNumber'],
                effectiveFrom: $entry['effectiveFrom'],
                label:         'v'.$entry['versionNumber'],
                sampleSize:    $entry['executions']->count(),
                metrics:       $rowMetrics,
                deltaVsPrior:  $delta,
            );

            $priorMetrics = $rowMetrics;
        }

        return new StrategyEvolutionReportResult(
            period:        $period,
            scope:         $scope,
            dataAsOf:      $this->dataAsOfFor($executions),
            sampleSize:    $executions->count(),
            strategyId:    (int) $strategy->id,
            strategyName:  (string) $strategy->name,
            minSampleSize: self::MIN_SAMPLE_SIZE,
            rows:          $rows,
        );
    }

    /**
     * @param  Collection<int, StrategyExecution>  $executions
     * @return array<string, MetricValue>
     */
    private function computeMetrics(Collection $executions): array
    {
        $out = [];
        foreach ($this->metrics as $metric) {
            $out[$metric->key()->value] = $metric->calculate($executions);
        }

        return $out;
    }

    /**
     * Per-metric (current − prior). Matches CohortAnalyzer's convention:
     * scale=4, sample size = min of contributing cohorts.
     *
     * @param  array<string, MetricValue>  $current
     * @param  array<string, MetricValue>  $prior
     * @return array<string, MetricValue>
     */
    private function computeDelta(array $current, array $prior): array
    {
        $delta = [];
        foreach ($current as $key => $currentValue) {
            $priorValue = $prior[$key] ?? null;
            if ($priorValue === null) {
                continue;
            }
            if (! $currentValue->hasSamples() || ! $priorValue->hasSamples()) {
                $delta[$key] = new MetricValue('0', 0, $currentValue->unit);
                continue;
            }
            $delta[$key] = new MetricValue(
                value:      bcsub($currentValue->value, $priorValue->value, 4),
                sampleSize: min($currentValue->sampleSize, $priorValue->sampleSize),
                unit:       $currentValue->unit,
            );
        }

        return $delta;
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
