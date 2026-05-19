<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Analytics\Enums\MetricKey;
use Carbon\CarbonImmutable;

/**
 * Narrative-ready report contract for workflow friction signals derived
 * from `workflow_events`.
 *
 * `totalEvents` reports the size of the underlying event stream — useful
 * context when a metric appears suspiciously stable (could be high
 * activity averaged out, or zero activity producing empty metrics).
 */
final readonly class WorkflowFrictionReportResult
{
    /**
     * @param  list<WorkflowFrictionReportRow>  $rows
     */
    public function __construct(
        public Period $period,
        public Scope $scope,
        public CarbonImmutable $dataAsOf,
        public int $totalEvents,
        public array $rows,
    ) {
    }

    public function row(MetricKey $key): ?WorkflowFrictionReportRow
    {
        foreach ($this->rows as $row) {
            if ($row->key === $key) {
                return $row;
            }
        }

        return null;
    }
}
