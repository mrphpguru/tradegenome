<?php

namespace Tests\Feature\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Queries\DailyRollupsInMonth;
use App\Domain\Analytics\Reports\PortfolioCalendarReport;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PortfolioCalendarReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;
    private Period $may2026Period;
    private string $tz = 'Asia/Kolkata';

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['timezone' => $this->tz]);
        $this->version = $this->makeStrategyVersion($this->user);

        $this->may2026Period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', $this->tz),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', $this->tz),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }

    public function test_rollup_sums_pnl_and_counts_executions_per_user_tz_day(): void
    {
        // Three closures on May 10 IST.
        $this->closedExecution('2026-05-10 09:30:00', '200');
        $this->closedExecution('2026-05-10 14:00:00', '-50');
        $this->closedExecution('2026-05-10 23:30:00', '125');

        // Two on May 11 IST.
        $this->closedExecution('2026-05-11 10:15:00', '80');
        $this->closedExecution('2026-05-11 11:00:00', '45');

        $result = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id), $this->tz);

        $may10 = $result->day('2026-05-10');
        $this->assertNotNull($may10);
        $this->assertSame(3, $may10->executionCount);
        $this->assertSame(275.0, (float) $may10->dayPnl);

        $may11 = $result->day('2026-05-11');
        $this->assertNotNull($may11);
        $this->assertSame(2, $may11->executionCount);
        $this->assertSame(125.0, (float) $may11->dayPnl);

        $this->assertSame(5, $result->monthlyExecutionCount);
        $this->assertSame(400.0, (float) $result->monthlyPnl);
    }

    public function test_trading_day_is_anchored_on_close_in_user_timezone_not_utc(): void
    {
        // 23:30 UTC on May 10 = 05:00 IST on May 11. Must land on May 11.
        $exec = StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => '300',
            'realized_r'          => '1.5',
            'planned_at'          => CarbonImmutable::parse('2026-05-10 21:00:00', 'UTC'),
            'opened_at'           => CarbonImmutable::parse('2026-05-10 22:00:00', 'UTC'),
            'closed_at'           => CarbonImmutable::parse('2026-05-10 23:30:00', 'UTC'),
        ]);
        $this->assertNotNull($exec);

        $result = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id), $this->tz);

        $this->assertNull($result->day('2026-05-10'));
        $this->assertNotNull($result->day('2026-05-11'));
        $this->assertSame(300.0, (float) $result->day('2026-05-11')->dayPnl);
    }

    public function test_review_gap_is_true_when_any_closed_execution_lacks_submitted_review(): void
    {
        // Day A: 2 closed, 1 has a submitted review, 1 has none → review gap present.
        $reviewed   = $this->closedExecution('2026-05-12 10:00:00', '+100');
        $unreviewed = $this->closedExecution('2026-05-12 11:00:00', '-30');
        $this->submittedReview($reviewed);

        // Day B: 1 closed, fully reviewed → no review gap.
        $bothReviewed = $this->closedExecution('2026-05-13 10:00:00', '+50');
        $this->submittedReview($bothReviewed);

        $result = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id), $this->tz);

        $this->assertTrue($result->day('2026-05-12')->hasReviewGap);
        $this->assertFalse($result->day('2026-05-13')->hasReviewGap);
        $this->assertTrue($result->hasAnyReviewGap);
    }

    public function test_scope_filters_by_user_and_strategy_version(): void
    {
        $other = User::factory()->create(['timezone' => $this->tz]);
        $otherVersion = $this->makeStrategyVersion($other);
        $secondVersion = $this->makeStrategyVersion($this->user);

        $this->closedExecution('2026-05-15 10:00:00', '100');                                 // ours, v1
        $this->closedExecution('2026-05-15 11:00:00', '200', strategyVersionId: $secondVersion->id);
        $this->closedExecution('2026-05-15 12:00:00', '999', userId: $other->id, strategyVersionId: $otherVersion->id);

        // Unscoped on strategy: ours sum only.
        $result = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id), $this->tz);
        $this->assertSame(300.0, (float) $result->day('2026-05-15')->dayPnl);
        $this->assertSame(2, $result->day('2026-05-15')->distinctStrategyVersionCount);

        // Scoped to v1: only the 100.
        $scoped = $this->makeReport()->build(
            $this->may2026Period,
            new Scope($this->user->id, strategyVersionId: $this->version->id),
            $this->tz,
        );
        $this->assertSame(100.0, (float) $scoped->day('2026-05-15')->dayPnl);
        $this->assertSame(1, $scoped->day('2026-05-15')->executionCount);
    }

    public function test_weekly_projection_sums_daily_into_iso_weeks(): void
    {
        // May 4 2026 is Monday. Two trades on May 5 (Tue) + May 6 (Wed).
        $this->closedExecution('2026-05-05 10:00:00', '150');
        $this->closedExecution('2026-05-06 11:00:00', '75');

        // One trade the following Monday (May 11).
        $this->closedExecution('2026-05-11 10:00:00', '50');

        $result = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id), $this->tz);
        $weeks = $this->makeReport()->weeklyProjection($result, $this->tz);

        $weekContainingMay5 = collect($weeks)->first(fn ($w) => $w['start'] <= '2026-05-05' && $w['end'] >= '2026-05-05');
        $this->assertNotNull($weekContainingMay5);
        $this->assertSame(225.0, (float) $weekContainingMay5['pnl']);
        $this->assertSame(2, $weekContainingMay5['executionCount']);

        $weekContainingMay11 = collect($weeks)->first(fn ($w) => $w['start'] <= '2026-05-11' && $w['end'] >= '2026-05-11');
        $this->assertNotNull($weekContainingMay11);
        $this->assertSame(50.0, (float) $weekContainingMay11['pnl']);
    }

    public function test_pnl_reconciles_with_raw_sum_for_the_period(): void
    {
        $this->closedExecution('2026-05-10 09:30:00', '200');
        $this->closedExecution('2026-05-10 14:00:00', '-50');
        $this->closedExecution('2026-05-15 10:00:00', '300');
        $this->closedExecution('2026-05-20 16:00:00', '-100');
        // Out-of-period: must NOT appear.
        $this->closedExecution('2026-04-30 23:00:00', '9999');

        $result = $this->makeReport()->build($this->may2026Period, new Scope($this->user->id), $this->tz);

        $rawSum = (float) StrategyExecution::query()
            ->where('user_id', $this->user->id)
            ->where('status', ExecutionStatus::Closed->value)
            ->where('closed_at', '>=', $this->may2026Period->start->utc())
            ->where('closed_at', '<',  $this->may2026Period->end->utc())
            ->sum('realized_pnl');

        $this->assertSame(350.0, (float) $result->monthlyPnl);
        $this->assertSame($rawSum, (float) $result->monthlyPnl);
    }

    /** Fixtures ----------------------------------------------- */

    private function makeReport(): PortfolioCalendarReport
    {
        return new PortfolioCalendarReport(new DailyRollupsInMonth);
    }

    /**
     * Closed at the given IST wall time; stored as UTC (matching the
     * convention of the rest of the analytics test fixtures and what
     * production code stores).
     */
    private function closedExecution(
        string $closedAtIst,
        string $pnl,
        ?int $userId = null,
        ?int $strategyVersionId = null,
    ): StrategyExecution {
        $closed = CarbonImmutable::parse($closedAtIst, $this->tz)->utc();

        return StrategyExecution::create([
            'user_id'             => $userId ?? $this->user->id,
            'strategy_version_id' => $strategyVersionId ?? $this->version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => $pnl,
            'realized_r'          => '1.0',
            'planned_at'          => $closed->subHour(),
            'opened_at'           => $closed->subHour(),
            'closed_at'           => $closed,
        ]);
    }

    private function submittedReview(StrategyExecution $exec): void
    {
        $review = ExecutionReview::create([
            'user_id'               => $exec->user_id,
            'strategy_execution_id' => $exec->id,
            'strategy_version_id'   => $exec->strategy_version_id,
            'status'                => 'submitted',
            'first_submitted_at'    => $exec->closed_at,
            'last_submitted_at'     => $exec->closed_at,
        ]);

        $version = ExecutionReviewVersion::create([
            'execution_review_id' => $review->id,
            'version_number'      => 1,
            'submitted_at'        => $exec->closed_at,
            'discipline_score'    => 80,
        ]);

        $review->update(['current_version_id' => $version->id]);
    }

    private function makeStrategyVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'S'.uniqid()]);

        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }
}
