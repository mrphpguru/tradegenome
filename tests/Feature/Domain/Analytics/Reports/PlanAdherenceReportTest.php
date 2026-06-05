<?php

namespace Tests\Feature\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Analytics\Reports\PlanAdherenceReport;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pure report-layer tests for PlanAdherenceReport. Two ratios over a
 * Period+Scope, with independent denominators (closed for capture,
 * reviewed for adherence) and bcmath-truncated values.
 */
class PlanAdherenceReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;
    private Period $may2026Period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->version = $this->makeStrategyVersion($this->user);
        $this->may2026Period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }

    public function test_empty_period_returns_zero_samples(): void
    {
        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(0, $report->closedSampleSize);
        $this->assertSame(0, $report->reviewedSampleSize);
        $this->assertSame(0, $report->planCapturedCount);
        $this->assertSame(0, $report->followedPlanYesCount);
        $this->assertSame(0, $report->planCapture->sampleSize);
        $this->assertSame(0, $report->subjectiveAdherence->sampleSize);
        $this->assertSame('0', $report->planCapture->value);
        $this->assertSame('0', $report->subjectiveAdherence->value);
    }

    public function test_plan_capture_requires_both_entry_and_stop(): void
    {
        // 4 closed in period: 2 with full plan, 1 entry-only, 1 with neither.
        $this->closedExecution('2026-05-10 10:00:00', plannedEntry: '100', plannedStop: '95');
        $this->closedExecution('2026-05-11 10:00:00', plannedEntry: '200', plannedStop: '190');
        $this->closedExecution('2026-05-12 10:00:00', plannedEntry: '300', plannedStop: null);
        $this->closedExecution('2026-05-13 10:00:00', plannedEntry: null, plannedStop: null);

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(4, $report->closedSampleSize);
        $this->assertSame(2, $report->planCapturedCount);
        $this->assertSame('0.5000', $report->planCapture->value);
        $this->assertSame(4, $report->planCapture->sampleSize);
    }

    public function test_subjective_adherence_counts_yes_in_reviewed_only(): void
    {
        // 5 closed: 4 reviewed (3 yes, 1 no), 1 unreviewed.
        $e1 = $this->closedExecution('2026-05-10 10:00:00');
        $this->attachReview($e1, PlanAdherenceAnswer::Yes);
        $e2 = $this->closedExecution('2026-05-11 10:00:00');
        $this->attachReview($e2, PlanAdherenceAnswer::Yes);
        $e3 = $this->closedExecution('2026-05-12 10:00:00');
        $this->attachReview($e3, PlanAdherenceAnswer::Yes);
        $e4 = $this->closedExecution('2026-05-13 10:00:00');
        $this->attachReview($e4, PlanAdherenceAnswer::No);
        $this->closedExecution('2026-05-14 10:00:00');

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(5, $report->closedSampleSize);
        $this->assertSame(4, $report->reviewedSampleSize);
        $this->assertSame(3, $report->followedPlanYesCount);
        // 3/4 = 0.7500 (bcmath truncates to 4dp, no rounding)
        $this->assertSame('0.7500', $report->subjectiveAdherence->value);
        $this->assertSame(4, $report->subjectiveAdherence->sampleSize);
    }

    public function test_partially_and_not_applicable_do_not_count_as_yes(): void
    {
        // 3 reviewed: 1 yes, 1 partially, 1 not_applicable
        $e1 = $this->closedExecution('2026-05-10 10:00:00');
        $this->attachReview($e1, PlanAdherenceAnswer::Yes);
        $e2 = $this->closedExecution('2026-05-11 10:00:00');
        $this->attachReview($e2, PlanAdherenceAnswer::Partially);
        $e3 = $this->closedExecution('2026-05-12 10:00:00');
        $this->attachReview($e3, PlanAdherenceAnswer::NotApplicable);

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(3, $report->reviewedSampleSize);
        $this->assertSame(1, $report->followedPlanYesCount);
        // bcmath: 1/3 at 4dp = 0.3333 (truncates, never rounds)
        $this->assertSame('0.3333', $report->subjectiveAdherence->value);
    }

    public function test_only_closed_executions_in_period_are_counted(): void
    {
        // 1 closed inside, 1 closed outside (april), 1 still open inside.
        $this->closedExecution('2026-04-15 10:00:00', plannedEntry: '100', plannedStop: '95');
        $this->closedExecution('2026-05-10 10:00:00', plannedEntry: '100', plannedStop: '95');
        // Still-open execution should not appear — query filters by status = closed.
        StrategyExecution::create([
            'user_id'               => $this->user->id,
            'strategy_version_id'   => $this->version->id,
            'symbol'                => 'NIFTY',
            'market'                => Market::NSE->value,
            'direction'             => Direction::Long->value,
            'execution_environment' => 'live',
            'planned_entry'         => '50',
            'planned_stop'          => '48',
            'status'                => ExecutionStatus::Open->value,
            'planned_at'            => CarbonImmutable::parse('2026-05-12 09:00:00'),
            'opened_at'             => CarbonImmutable::parse('2026-05-12 09:30:00'),
        ]);

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(1, $report->closedSampleSize);
        $this->assertSame(1, $report->planCapturedCount);
        $this->assertSame('1.0000', $report->planCapture->value);
    }

    public function test_reviewed_zero_returns_zero_value_for_adherence(): void
    {
        // 2 closed, none reviewed.
        $this->closedExecution('2026-05-10 10:00:00', plannedEntry: '100', plannedStop: '95');
        $this->closedExecution('2026-05-11 10:00:00', plannedEntry: '200', plannedStop: '190');

        $report = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id));

        $this->assertSame(2, $report->closedSampleSize);
        $this->assertSame(0, $report->reviewedSampleSize);
        $this->assertSame('0', $report->subjectiveAdherence->value);
        $this->assertSame(0, $report->subjectiveAdherence->sampleSize);
        // Capture is independent and still computed
        $this->assertSame('1.0000', $report->planCapture->value);
    }

    private function makeReport(): PlanAdherenceReport
    {
        return new PlanAdherenceReport(new ClosedExecutionsInPeriod);
    }

    private function makeStrategyVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'S']);

        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }

    private function closedExecution(
        string $closedAt,
        ?string $plannedEntry = null,
        ?string $plannedStop = null,
    ): StrategyExecution {
        $closed = CarbonImmutable::parse($closedAt);

        return StrategyExecution::create([
            'user_id'               => $this->user->id,
            'strategy_version_id'   => $this->version->id,
            'symbol'                => 'NIFTY',
            'market'                => Market::NSE->value,
            'direction'             => Direction::Long->value,
            'execution_environment' => 'live',
            'planned_entry'         => $plannedEntry,
            'planned_stop'          => $plannedStop,
            'realized_pnl'          => '100',
            'realized_r'            => '1.00',
            'status'                => ExecutionStatus::Closed->value,
            'planned_at'            => $closed->subHour(),
            'opened_at'             => $closed->subMinutes(30),
            'closed_at'             => $closed,
        ]);
    }

    private function attachReview(StrategyExecution $exec, PlanAdherenceAnswer $followedPlan): ExecutionReviewVersion
    {
        $review = ExecutionReview::create([
            'user_id'               => $exec->user_id,
            'strategy_execution_id' => $exec->id,
            'strategy_version_id'   => $exec->strategy_version_id,
            'status'                => ExecutionReviewStatus::Submitted->value,
        ]);

        $version = ExecutionReviewVersion::create([
            'execution_review_id' => $review->id,
            'version_number'      => 1,
            'followed_plan'       => $followedPlan->value,
            'submitted_at'        => $exec->closed_at,
        ]);

        $review->forceFill(['current_version_id' => $version->id])->save();

        return $version;
    }
}
