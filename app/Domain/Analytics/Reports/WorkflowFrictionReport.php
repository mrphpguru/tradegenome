<?php

namespace App\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\DTOs\WorkflowFrictionReportResult;
use App\Domain\Analytics\DTOs\WorkflowFrictionReportRow;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Queries\WorkflowEventsInPeriod;
use App\Domain\Analytics\Support\Percentile;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Category 5 report (docs/task.md): friction signals derived from
 * `workflow_events`. Surfaces where the trader is hesitating, failing,
 * reflecting late, or abandoning workflows — all from server-side
 * events that already exist.
 *
 * Descriptive metrics only. Reports the median lag in minutes/seconds,
 * counts of failures, counts of abandonments. Never asserts WHY
 * something is happening — that interpretation belongs to a later
 * coaching/AI layer.
 *
 * Time-pairing logic lives in this report rather than in a Query
 * because it's report-specific composition. Queries stay strictly
 * retrieval — they do not compose adjacent events.
 */
final class WorkflowFrictionReport
{
    public function __construct(
        private readonly WorkflowEventsInPeriod $query,
    ) {
    }

    public function build(Period $period, Scope $scope): WorkflowFrictionReportResult
    {
        $events = $this->query->run($period, $scope);

        $rows = [
            $this->reflectionLagRow($events),
            $this->decisionHesitationRow($events),
            $this->actionFailureRateRow($events),
            $this->abandonedWorkflowCountRow($events),
        ];

        return new WorkflowFrictionReportResult(
            period:      $period,
            scope:       $scope,
            dataAsOf:    $this->dataAsOfFor($events),
            totalEvents: $events->count(),
            rows:        $rows,
        );
    }

    /**
     * Median minutes between `execution.closed` and the matching
     * `journal.saved` for the same execution.
     *
     * @param  Collection<int, WorkflowEvent>  $events
     */
    private function reflectionLagRow(Collection $events): WorkflowFrictionReportRow
    {
        $lagsMinutes = [];

        foreach ($events->where('event_type', 'execution.closed') as $closedEvent) {
            $matchingJournal = $this->findNextEventForSubject(
                $events,
                $closedEvent,
                'journal.saved',
            );
            if ($matchingJournal === null) {
                continue;
            }

            $lagsMinutes[] = $matchingJournal->happened_at->diffInMinutes(
                $closedEvent->happened_at,
                absolute: true,
            );
        }

        $value = $this->medianMetric($lagsMinutes, 'minutes');

        return new WorkflowFrictionReportRow(
            key:         MetricKey::ReflectionLagMedianMinutes,
            label:       'Reflection lag (median minutes)',
            value:       $value,
            description: 'Median minutes between execution.closed and the matching journal.saved event.',
        );
    }

    /**
     * Median seconds between `execution.opened` and the first
     * `execution.leg_added` for the same execution. Reads as "how long
     * after opening did the trader take their next action."
     *
     * @param  Collection<int, WorkflowEvent>  $events
     */
    private function decisionHesitationRow(Collection $events): WorkflowFrictionReportRow
    {
        $lagsSeconds = [];

        foreach ($events->where('event_type', 'execution.opened') as $openedEvent) {
            $firstLeg = $this->findNextEventForSubject(
                $events,
                $openedEvent,
                'execution.leg_added',
            );
            if ($firstLeg === null) {
                continue;
            }

            $lagsSeconds[] = $firstLeg->happened_at->diffInSeconds(
                $openedEvent->happened_at,
                absolute: true,
            );
        }

        $value = $this->medianMetric($lagsSeconds, 'seconds');

        return new WorkflowFrictionReportRow(
            key:         MetricKey::DecisionHesitationMedianSeconds,
            label:       'Decision hesitation (median seconds)',
            value:       $value,
            description: 'Median seconds between execution.opened and the first execution.leg_added for the same execution.',
        );
    }

    /**
     * Failed form actions per attempted form action. Numerator counts
     * `execution.action_failed` events; denominator counts the successful
     * verbs they would have produced (plan/open/leg/close/cancel/abandon)
     * plus the failures themselves (every attempt counts once).
     *
     * @param  Collection<int, WorkflowEvent>  $events
     */
    private function actionFailureRateRow(Collection $events): WorkflowFrictionReportRow
    {
        $failures = $events->where('event_type', 'execution.action_failed')->count();
        $successful = $events->whereIn('event_type', [
            'execution.planned',
            'execution.opened',
            'execution.leg_added',
            'execution.closed',
            'execution.cancelled',
            'execution.abandoned',
        ])->count();

        $attempts = $failures + $successful;

        if ($attempts === 0) {
            $value = MetricValue::empty('pct');
        } else {
            $value = new MetricValue(
                value:      bcdiv((string) $failures, (string) $attempts, 4),
                sampleSize: $attempts,
                unit:       'pct',
            );
        }

        return new WorkflowFrictionReportRow(
            key:         MetricKey::ActionFailureRate,
            label:       'Action failure rate',
            value:       $value,
            description: 'Fraction of form-action attempts that produced an execution.action_failed event.',
        );
    }

    /**
     * @param  Collection<int, WorkflowEvent>  $events
     */
    private function abandonedWorkflowCountRow(Collection $events): WorkflowFrictionReportRow
    {
        $count = $events->where('event_type', 'execution.abandoned')->count();

        $value = new MetricValue(
            value:      (string) $count,
            sampleSize: $count,
            unit:       'count',
        );

        return new WorkflowFrictionReportRow(
            key:         MetricKey::AbandonedWorkflowCount,
            label:       'Abandoned workflows',
            value:       $value,
            description: 'Count of execution.abandoned events in the period.',
        );
    }

    /**
     * Find the earliest event of a given type that happened after the
     * reference event AND has the same subject (typically the same
     * execution). Events are pre-sorted by happened_at ascending in the
     * query, so the first match is the earliest.
     *
     * @param  Collection<int, WorkflowEvent>  $events
     */
    private function findNextEventForSubject(
        Collection $events,
        WorkflowEvent $reference,
        string $eventType,
    ): ?WorkflowEvent {
        if ($reference->subject_id === null || $reference->subject_type === null) {
            return null;
        }

        foreach ($events as $candidate) {
            if ($candidate->event_type !== $eventType) {
                continue;
            }
            if ($candidate->subject_type !== $reference->subject_type) {
                continue;
            }
            if ((int) $candidate->subject_id !== (int) $reference->subject_id) {
                continue;
            }
            if (! $candidate->happened_at->gt($reference->happened_at)) {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    /**
     * @param  list<int|float>  $values
     */
    private function medianMetric(array $values, string $unit): MetricValue
    {
        if ($values === []) {
            return MetricValue::empty($unit);
        }

        $median = Percentile::median($values) ?? 0.0;

        return new MetricValue(
            value:      number_format($median, 1, '.', ''),
            sampleSize: count($values),
            unit:       $unit,
        );
    }

    /**
     * @param  Collection<int, WorkflowEvent>  $events
     */
    private function dataAsOfFor(Collection $events): CarbonImmutable
    {
        $maxTs = $events
            ->map(fn (WorkflowEvent $e) => $e->updated_at?->getTimestamp() ?? $e->happened_at?->getTimestamp() ?? 0)
            ->max() ?? 0;

        return CarbonImmutable::createFromTimestamp($maxTs ?: time());
    }
}
