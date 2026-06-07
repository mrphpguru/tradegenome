<?php

namespace Tests\Feature\Domain\Preparation;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Preparation\Models\DailyPreparation;
use App\Domain\Preparation\Models\TradePlan;
use App\Domain\Preparation\Models\TradePlanScenario;
use App\Domain\Preparation\Services\DailyScorecardBuilder;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyScorecardBuilderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;
    private string $tz = 'Asia/Kolkata';
    private string $date = '2026-05-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['timezone' => $this->tz]);
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'S']);
        $this->version = StrategyVersion::create([
            'strategy_id' => $strategy->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
        ]);
    }

    public function test_prep_only_day_scores_preparation_and_marks_trade_dims_not_applicable(): void
    {
        $prep = $this->prep(bias: true, withPlan: true, withScenario: true);

        $card = $this->builder()->build($this->user->id, $this->date, $this->tz, $prep);

        $this->assertSame(100, $this->dim($card, 'preparation')->score);
        $this->assertNull($this->dim($card, 'plan_linkage')->score);
        $this->assertNull($this->dim($card, 'risk_plan')->score);
        $this->assertNull($this->dim($card, 'plan_adherence')->score);
        $this->assertNull($this->dim($card, 'reflection')->score);
        $this->assertSame(100, $card->overall);
        $this->assertSame(1, $card->applicableCount);
    }

    public function test_fully_dressed_day_scores_every_dimension(): void
    {
        $prep = $this->prep(bias: true, withPlan: true, withScenario: true);
        $plan = $prep->tradePlans->first();

        $exec = $this->closedExecution(stop: '95', tradePlanId: $plan->id);
        $this->reviewFollowedPlan($exec);
        $this->journal($exec);

        $card = $this->builder()->build($this->user->id, $this->date, $this->tz, $prep->refresh());

        $this->assertSame(100, $this->dim($card, 'plan_linkage')->score);
        $this->assertSame(100, $this->dim($card, 'risk_plan')->score);
        $this->assertSame(100, $this->dim($card, 'plan_adherence')->score);
        $this->assertSame(100, $this->dim($card, 'reflection')->score);
        $this->assertSame(100, $card->overall);
        $this->assertSame(5, $card->applicableCount);
    }

    public function test_partial_day_truncates_the_overall(): void
    {
        // Prep has bias only — no plan, no scenario → 1/3 = 33.
        $prep = $this->prep(bias: true, withPlan: false, withScenario: false);

        // One closed trade: not plan-linked, no stop, no review, no journal.
        $this->closedExecution(stop: null, tradePlanId: null);

        $card = $this->builder()->build($this->user->id, $this->date, $this->tz, $prep);

        $this->assertSame(33, $this->dim($card, 'preparation')->score);
        $this->assertSame(0, $this->dim($card, 'plan_linkage')->score);
        $this->assertSame(0, $this->dim($card, 'risk_plan')->score);
        $this->assertNull($this->dim($card, 'plan_adherence')->score); // no reviewed trades
        $this->assertSame(0, $this->dim($card, 'reflection')->score);
        // applicable = prep(33) + linkage(0) + risk(0) + reflection(0) = 33 / 4 = 8.25 → 8
        $this->assertSame(8, $card->overall);
        $this->assertSame(4, $card->applicableCount);
    }

    public function test_readiness_dimension_averages_checklist_completion(): void
    {
        $prep = $this->prep(bias: true, withPlan: true, withScenario: true);
        $exec = $this->closedExecution(stop: '95', tradePlanId: null);

        // 3 of 5 items confirmed → readiness 60.
        \App\Domain\Preparation\Models\ExecutionChecklist::create([
            'strategy_execution_id' => $exec->id, 'user_id' => $this->user->id,
            'bias_confirmed' => true, 'trend_confirmed' => true, 'risk_calculated' => true,
        ]);

        $card = $this->builder()->build($this->user->id, $this->date, $this->tz, $prep);

        $this->assertSame(60, $this->dim($card, 'readiness')->score);
    }

    public function test_readiness_dimension_is_not_applicable_without_a_checklist(): void
    {
        $prep = $this->prep(bias: true, withPlan: true, withScenario: true);
        $this->closedExecution(stop: '95', tradePlanId: null);

        $card = $this->builder()->build($this->user->id, $this->date, $this->tz, $prep);

        $this->assertNull($this->dim($card, 'readiness')->score);
    }

    /** Fixtures ------------------------------------------------ */

    private function builder(): DailyScorecardBuilder
    {
        return new DailyScorecardBuilder();
    }

    private function dim($card, string $key)
    {
        foreach ($card->dimensions as $d) {
            if ($d->key === $key) {
                return $d;
            }
        }
        $this->fail("dimension {$key} not found");
    }

    private function prep(bool $bias, bool $withPlan, bool $withScenario): DailyPreparation
    {
        $prep = DailyPreparation::create([
            'user_id' => $this->user->id,
            'prep_date' => $this->date,
            'market_bias' => $bias ? 'bullish' : null,
        ]);

        if ($withPlan) {
            $plan = TradePlan::create([
                'daily_preparation_id' => $prep->id,
                'user_id' => $this->user->id,
                'symbol' => 'NIFTY',
                'market' => Market::NSE->value,
                'strategy_version_id' => $this->version->id,
            ]);
            if ($withScenario) {
                TradePlanScenario::create([
                    'trade_plan_id' => $plan->id, 'user_id' => $this->user->id,
                    'type' => 'bullish', 'entry' => '100', 'stop' => '95', 'target' => '110',
                ]);
            }
        }

        return $prep->refresh();
    }

    private function closedExecution(?string $stop, ?int $tradePlanId): StrategyExecution
    {
        $closed = CarbonImmutable::parse($this->date.' 10:00:00', $this->tz)->utc();

        return StrategyExecution::create([
            'user_id' => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'trade_plan_id' => $tradePlanId,
            'symbol' => 'NIFTY',
            'market' => Market::NSE->value,
            'direction' => Direction::Long->value,
            'status' => ExecutionStatus::Closed->value,
            'realized_pnl' => '120',
            'realized_r' => '1.00',
            'planned_stop' => $stop,
            'planned_at' => $closed->subHour(),
            'opened_at' => $closed->subHour(),
            'closed_at' => $closed,
        ]);
    }

    private function reviewFollowedPlan(StrategyExecution $execution): void
    {
        $review = ExecutionReview::create([
            'user_id' => $execution->user_id,
            'strategy_execution_id' => $execution->id,
            'strategy_version_id' => $execution->strategy_version_id,
            'status' => 'submitted',
            'first_submitted_at' => $execution->closed_at,
            'last_submitted_at' => $execution->closed_at,
        ]);
        $version = ExecutionReviewVersion::create([
            'execution_review_id' => $review->id,
            'version_number' => 1,
            'followed_plan' => 'yes',
            'submitted_at' => $execution->closed_at,
        ]);
        $review->update(['current_version_id' => $version->id]);
    }

    private function journal(StrategyExecution $execution): void
    {
        JournalEntry::create([
            'strategy_execution_id' => $execution->id,
            'execution_notes' => 'Noted the entry context.',
        ]);
    }
}
