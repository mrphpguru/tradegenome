<?php

namespace Tests\Feature\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Queries\ReviewVersionsInPeriod;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReviewVersionsInPeriodTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private ExecutionReview $review;
    private Period $may2026Period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->review = $this->makeReview($this->user);

        $this->may2026Period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }

    public function test_returns_versions_inside_period(): void
    {
        $inside = $this->version($this->review, 1, '2026-05-10 10:00:00');
        $this->version($this->review, 2, '2026-04-20 10:00:00'); // before
        $this->version($this->review, 3, '2026-06-15 10:00:00'); // after

        $result = (new ReviewVersionsInPeriod)->run($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(1, $result);
        $this->assertSame($inside->id, $result->first()->id);
    }

    public function test_includes_multiple_versions_of_same_review(): void
    {
        $v1 = $this->version($this->review, 1, '2026-05-10 10:00:00');
        $v2 = $this->version($this->review, 2, '2026-05-15 10:00:00');
        $v3 = $this->version($this->review, 3, '2026-05-20 10:00:00');

        $result = (new ReviewVersionsInPeriod)->run($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(3, $result);
        $this->assertSame(
            [$v1->id, $v2->id, $v3->id],
            $result->pluck('id')->all(),
            'should be ordered by submitted_at ascending',
        );
    }

    public function test_excludes_versions_of_other_users(): void
    {
        $other = User::factory()->create();
        $otherReview = $this->makeReview($other);
        $this->version($otherReview, 1, '2026-05-10 10:00:00');

        $mine = $this->version($this->review, 1, '2026-05-12 10:00:00');

        $result = (new ReviewVersionsInPeriod)->run($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(1, $result);
        $this->assertSame($mine->id, $result->first()->id);
    }

    /** Helpers ----------------------------------------------- */

    private function makeReview(User $user): ExecutionReview
    {
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'S']);
        $version  = StrategyVersion::create([
            'strategy_id' => $strategy->id, 'version_number' => 1,
            'is_active' => true, 'effective_from' => now(),
        ]);
        $execution = StrategyExecution::create([
            'user_id'             => $user->id,
            'strategy_version_id' => $version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'planned_at'          => CarbonImmutable::parse('2026-05-09 09:00:00'),
            'opened_at'           => CarbonImmutable::parse('2026-05-09 09:15:00'),
            'closed_at'           => CarbonImmutable::parse('2026-05-09 15:30:00'),
        ]);

        return ExecutionReview::create([
            'user_id'               => $user->id,
            'strategy_execution_id' => $execution->id,
            'strategy_version_id'   => $version->id,
            'status'                => ExecutionReviewStatus::Submitted->value,
        ]);
    }

    private function version(ExecutionReview $review, int $n, string $submittedAt): ExecutionReviewVersion
    {
        return ExecutionReviewVersion::create([
            'execution_review_id' => $review->id,
            'version_number'      => $n,
            'submitted_at'        => CarbonImmutable::parse($submittedAt, 'UTC'),
        ]);
    }
}
