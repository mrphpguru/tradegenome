<?php

namespace App\Domain\Analytics\Metrics;

use App\Domain\Analytics\DTOs\CohortReport;
use App\Domain\Analytics\DTOs\CohortReportRow;
use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Metrics\Contracts\ExecutionMetric;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;

/**
 * The canonical correlation primitive (see docs/ANALYTICS_FOUNDATION.md §7).
 *
 * Splits a Collection of closed executions into a "matching" cohort and
 * its complement by an arbitrary predicate, runs every supplied metric
 * on both sides, and returns a CohortReport with a per-metric delta.
 *
 * Never labels deltas "significant" — that's a coaching decision and is
 * out of scope. Sample sizes accompany every value.
 */
final class CohortAnalyzer
{
    /**
     * @param  Collection<int, \App\Domain\Execution\Models\StrategyExecution>  $closedExecutions
     * @param  Closure(\App\Domain\Execution\Models\StrategyExecution): bool  $predicate
     * @param  list<ExecutionMetric>  $metrics
     */
    public function analyze(
        Collection $closedExecutions,
        Closure $predicate,
        array $metrics,
        string $name,
        string $matchingLabel,
        string $complementLabel,
        Period $period,
        Scope $scope,
    ): CohortReport {
        $matching   = $closedExecutions->filter($predicate)->values();
        $complement = $closedExecutions->reject($predicate)->values();

        $matchingRow   = $this->buildRow($matchingLabel, $matching, $metrics);
        $complementRow = $this->buildRow($complementLabel, $complement, $metrics);

        return new CohortReport(
            name:       $name,
            period:     $period,
            scope:      $scope,
            dataAsOf:   $this->dataAsOfFor($closedExecutions),
            matching:   $matchingRow,
            complement: $complementRow,
            delta:      $this->buildDelta($matchingRow, $complementRow),
        );
    }

    /**
     * @param  Collection<int, \App\Domain\Execution\Models\StrategyExecution>  $subset
     * @param  list<ExecutionMetric>  $metrics
     */
    private function buildRow(string $label, Collection $subset, array $metrics): CohortReportRow
    {
        $values = [];
        foreach ($metrics as $metric) {
            $values[$metric->key()->value] = $metric->calculate($subset);
        }

        return new CohortReportRow(
            label:      $label,
            sampleSize: $subset->count(),
            metrics:    $values,
        );
    }

    /**
     * Per-metric (matching - complement). The delta's sampleSize is
     * intentionally the smaller of the two cohorts — it's the binding
     * constraint on how much faith to place in the delta.
     *
     * @return array<string, MetricValue>
     */
    private function buildDelta(CohortReportRow $matching, CohortReportRow $complement): array
    {
        $delta = [];

        foreach ($matching->metrics as $key => $matchingValue) {
            $complementValue = $complement->metric(
                \App\Domain\Analytics\Enums\MetricKey::from($key)
            );

            if ($complementValue === null) {
                continue;
            }

            // Both sides need samples for the delta to mean anything.
            if (! $matchingValue->hasSamples() || ! $complementValue->hasSamples()) {
                $delta[$key] = new MetricValue(
                    value:      '0',
                    sampleSize: 0,
                    unit:       $matchingValue->unit,
                );
                continue;
            }

            $delta[$key] = new MetricValue(
                value:      bcsub($matchingValue->value, $complementValue->value, 4),
                sampleSize: min($matchingValue->sampleSize, $complementValue->sampleSize),
                unit:       $matchingValue->unit,
            );
        }

        return $delta;
    }

    /**
     * @param  Collection<int, \App\Domain\Execution\Models\StrategyExecution>  $executions
     */
    private function dataAsOfFor(Collection $executions): CarbonImmutable
    {
        $maxUpdated = $executions
            ->map(fn ($e) => $e->updated_at?->getTimestamp() ?? 0)
            ->max() ?? 0;

        return CarbonImmutable::createFromTimestamp($maxUpdated ?: time());
    }
}
