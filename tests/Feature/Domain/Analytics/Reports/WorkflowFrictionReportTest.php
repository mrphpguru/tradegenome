<?php

namespace Tests\Feature\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Queries\WorkflowEventsInPeriod;
use App\Domain\Analytics\Reports\WorkflowFrictionReport;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkflowFrictionReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Period $may2026Period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->may2026Period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }

    public function test_empty_event_stream_returns_empty_metrics(): void
    {
        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(0, $report->totalEvents);
        $this->assertCount(4, $report->rows);
        foreach ($report->rows as $row) {
            $this->assertFalse($row->value->hasSamples(), "row {$row->key->value} should have no samples on empty input");
        }
    }

    public function test_reflection_lag_median_pairs_close_with_journal_for_same_execution(): void
    {
        // Three (close → journal) pairs with lags 10, 20, 60 minutes → median 20.
        $this->event('execution.closed', '2026-05-10 10:00:00', subjectId: 100);
        $this->event('journal.saved',    '2026-05-10 10:10:00', subjectId: 100); // 10 min

        $this->event('execution.closed', '2026-05-11 11:00:00', subjectId: 101);
        $this->event('journal.saved',    '2026-05-11 11:20:00', subjectId: 101); // 20 min

        $this->event('execution.closed', '2026-05-12 12:00:00', subjectId: 102);
        $this->event('journal.saved',    '2026-05-12 13:00:00', subjectId: 102); // 60 min

        // A closed event with no matching journal — should be excluded from the lag set.
        $this->event('execution.closed', '2026-05-13 09:00:00', subjectId: 103);

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $row = $report->row(MetricKey::ReflectionLagMedianMinutes);
        $this->assertSame('20.0', $row->value->value);
        $this->assertSame(3, $row->value->sampleSize, 'unpaired close excluded');
        $this->assertSame('minutes', $row->value->unit);
    }

    public function test_decision_hesitation_pairs_opened_with_first_leg_added(): void
    {
        // Lags 30, 60, 120 seconds → median 60.
        $this->event('execution.opened',    '2026-05-10 14:00:00', subjectId: 200);
        $this->event('execution.leg_added', '2026-05-10 14:00:30', subjectId: 200); // 30s

        $this->event('execution.opened',    '2026-05-10 15:00:00', subjectId: 201);
        $this->event('execution.leg_added', '2026-05-10 15:01:00', subjectId: 201); // 60s

        $this->event('execution.opened',    '2026-05-10 16:00:00', subjectId: 202);
        $this->event('execution.leg_added', '2026-05-10 16:02:00', subjectId: 202); // 120s
        // A LATER leg_added for execution 202 should not displace the first.
        $this->event('execution.leg_added', '2026-05-10 16:05:00', subjectId: 202);

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $row = $report->row(MetricKey::DecisionHesitationMedianSeconds);
        $this->assertSame('60.0', $row->value->value);
        $this->assertSame(3, $row->value->sampleSize);
        $this->assertSame('seconds', $row->value->unit);
    }

    public function test_action_failure_rate_uses_attempts_as_denominator(): void
    {
        // 2 failures + 6 successful verbs = 8 attempts → 0.25 failure rate
        $this->event('execution.action_failed', '2026-05-10 09:00:00', subjectId: null);
        $this->event('execution.action_failed', '2026-05-10 09:01:00', subjectId: null);

        $this->event('execution.planned',   '2026-05-10 09:02:00', subjectId: 300);
        $this->event('execution.opened',    '2026-05-10 09:03:00', subjectId: 300);
        $this->event('execution.leg_added', '2026-05-10 09:04:00', subjectId: 300);
        $this->event('execution.closed',    '2026-05-10 09:05:00', subjectId: 300);
        $this->event('execution.cancelled', '2026-05-10 09:06:00', subjectId: 301);
        $this->event('execution.abandoned', '2026-05-10 09:07:00', subjectId: 302);

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $row = $report->row(MetricKey::ActionFailureRate);
        // 2 / (2 + 6) = 0.2500
        $this->assertSame('0.2500', $row->value->value);
        $this->assertSame(8, $row->value->sampleSize);
        $this->assertSame('pct', $row->value->unit);
    }

    public function test_abandoned_workflow_count_is_raw_event_count(): void
    {
        $this->event('execution.abandoned', '2026-05-10 09:00:00', subjectId: 400);
        $this->event('execution.abandoned', '2026-05-11 09:00:00', subjectId: 401);
        $this->event('execution.abandoned', '2026-05-12 09:00:00', subjectId: 402);
        $this->event('execution.closed',    '2026-05-13 09:00:00', subjectId: 403); // not abandoned

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $row = $report->row(MetricKey::AbandonedWorkflowCount);
        $this->assertSame('3', $row->value->value);
        $this->assertSame(3, $row->value->sampleSize);
        $this->assertSame('count', $row->value->unit);
    }

    public function test_excludes_other_users(): void
    {
        $other = User::factory()->create();
        $this->event('execution.abandoned', '2026-05-10 09:00:00', subjectId: 500, user: $other);
        $this->event('execution.abandoned', '2026-05-11 09:00:00', subjectId: 501);

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(1, $report->row(MetricKey::AbandonedWorkflowCount)->value->sampleSize);
    }

    public function test_descriptions_are_descriptive_not_interpretive(): void
    {
        $this->event('execution.abandoned', '2026-05-10 09:00:00', subjectId: 600);

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $forbidden = [
            'causes', 'caused', 'because', 'leads to', 'results in',
            'proves', 'significant', 'significantly',
            'bad', 'good', 'should', 'avoid', 'always', 'never',
            'distracted', 'undisciplined', 'impatient', 'reckless',
        ];
        foreach ($report->rows as $row) {
            foreach ($forbidden as $word) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    $row->description,
                    "Row {$row->key->value} description must stay descriptive — '{$word}' is interpretive language.",
                );
            }
        }
    }

    /** Helpers ----------------------------------------------- */

    private function makeReport(): WorkflowFrictionReport
    {
        return new WorkflowFrictionReport(new WorkflowEventsInPeriod);
    }

    private function event(
        string $type,
        string $happenedAt,
        ?int $subjectId,
        ?User $user = null,
    ): WorkflowEvent {
        return WorkflowEvent::create([
            'user_id'      => ($user ?? $this->user)->id,
            'event_type'   => $type,
            'subject_type' => $subjectId !== null ? 'execution' : null,
            'subject_id'   => $subjectId,
            'context'      => [],
            'session_hash' => str_repeat('a', 64),
            'happened_at'  => CarbonImmutable::parse($happenedAt, 'UTC'),
        ]);
    }
}
