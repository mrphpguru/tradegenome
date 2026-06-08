<?php

namespace Tests\Feature\Domain\Insights;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Insights\Builders\PlanAdherenceBaselineFactory;
use App\Domain\Insights\Builders\PlanAdherenceBuilder;
use App\Domain\Insights\Cards\PlanAdherenceCard;
use App\Domain\Insights\Enums\CardKey;
use App\Domain\Insights\Services\InsightService;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Insights\WorkflowReflectionInsights;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * AN-2 Plan Adherence card — verifies the insufficient-sample copy,
 * the sufficient-sample narrative, the forbidden-vocabulary guard, and
 * the Livewire render path.
 *
 * All fixtures anchor at "now - N days" so the builder's 30-day rolling
 * window picks them up regardless of when the suite runs.
 */
class PlanAdherenceInsightTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->version = $this->makeStrategyVersion($this->user);
    }

    public function test_card_always_appears_even_with_zero_data(): void
    {
        $this->actingAs($this->user);
        $cards = app(InsightService::class)->forPlanAdherence($this->user);

        $this->assertCount(1, $cards);
        $card = $cards[0];

        $this->assertInstanceOf(PlanAdherenceCard::class, $card);
        $this->assertSame(CardKey::PlanAdherence, $card->key);
        $this->assertFalse($card->sufficientSample);
        $this->assertStringContainsString('Not enough reviewed trades yet', $card->observation);
        $this->assertStringContainsString('need at least 5', $card->observation);
        $this->assertStringContainsString('last 30 days', $card->observation);
    }

    public function test_insufficient_sample_copy_shows_current_counts(): void
    {
        // 3 closed in window, 2 reviewed — still below the 5-reviewed threshold.
        for ($i = 0; $i < 3; $i++) {
            $exec = $this->closedExecutionWithinWindow($i, plannedEntry: '100', plannedStop: '95');
            if ($i < 2) {
                $this->attachReview($exec, PlanAdherenceAnswer::Yes);
            }
        }

        $card = $this->card();
        $this->assertFalse($card->sufficientSample);
        $this->assertStringContainsString('Currently n=2 reviewed of 3 closed', $card->observation);
    }

    public function test_sufficient_sample_renders_both_percentages(): void
    {
        // 8 closed: 6 reviewed (5 yes, 1 no), 4 with full plan, 4 without.
        $patterns = [
            ['plan' => true,  'review' => PlanAdherenceAnswer::Yes],
            ['plan' => true,  'review' => PlanAdherenceAnswer::Yes],
            ['plan' => true,  'review' => PlanAdherenceAnswer::Yes],
            ['plan' => true,  'review' => PlanAdherenceAnswer::Yes],
            ['plan' => false, 'review' => PlanAdherenceAnswer::Yes],
            ['plan' => false, 'review' => PlanAdherenceAnswer::No],
            ['plan' => false, 'review' => null],
            ['plan' => false, 'review' => null],
        ];

        foreach ($patterns as $i => $p) {
            $exec = $this->closedExecutionWithinWindow(
                $i,
                plannedEntry: $p['plan'] ? '100' : null,
                plannedStop:  $p['plan'] ? '95'  : null,
            );
            if ($p['review'] !== null) {
                $this->attachReview($exec, $p['review']);
            }
        }

        $card = $this->card();

        $this->assertTrue($card->sufficientSample);
        // 5 of 6 reviewed marked "yes" → 83% (truncated)
        $this->assertStringContainsString('Marked plan adherence as "yes" on 5 of 6 reviewed trades (83%)', $card->observation);
        // 4 of 8 closed had a written plan → 50%
        $this->assertStringContainsString('Pre-trade plan recorded on 4 of 8 closed trades (50%)', $card->observation);
        $this->assertStringContainsString('Last 30 days', $card->observation);
    }

    public function test_old_executions_outside_thirty_day_window_do_not_count(): void
    {
        // 6 reviewed trades 60 days ago — should NOT cross the threshold.
        $tooOld = CarbonImmutable::now()->subDays(60);
        for ($i = 0; $i < 6; $i++) {
            $exec = $this->closedExecutionAt($tooOld->addHours($i), plannedEntry: '100', plannedStop: '95');
            $this->attachReview($exec, PlanAdherenceAnswer::Yes);
        }

        $card = $this->card();
        $this->assertFalse($card->sufficientSample);
        $this->assertStringContainsString('n=0 reviewed of 0 closed', $card->observation);
    }

    public function test_observations_avoid_judgmental_and_trait_vocabulary(): void
    {
        // Seed enough reviewed trades to render the sufficient-sample copy.
        for ($i = 0; $i < 6; $i++) {
            $exec = $this->closedExecutionWithinWindow($i, plannedEntry: '100', plannedStop: '95');
            $this->attachReview($exec, PlanAdherenceAnswer::Yes);
        }

        $card = $this->card();
        $this->assertTrue($card->sufficientSample);

        $forbidden = [
            // non-causal guard
            'causes', 'caused', 'because', 'leads to', 'results in',
            'proves', 'significant', 'should', 'avoid',
            // surveillance / behavior-monitoring
            'monitoring', 'monitored', 'surveillance', 'tracking you',
            // trait language
            'tend', 'tendency', 'often', 'rarely', 'consistently',
            'habit', 'habitually', 'pattern of', 'prone to',
            // value judgment
            'bad', 'good', 'better', 'worse', 'poor', 'excellent',
            'disciplined', 'undisciplined', 'lazy', 'careful',
        ];
        foreach ($forbidden as $word) {
            $this->assertStringNotContainsStringIgnoringCase(
                $word,
                $card->observation,
                "PlanAdherence observation must stay descriptive — '{$word}' is judgmental / trait language."
            );
            $this->assertStringNotContainsStringIgnoringCase(
                $word,
                $card->title,
                "PlanAdherence title must stay descriptive — '{$word}' is judgmental / trait language."
            );
        }
    }

    public function test_baseline_factory_uses_thirty_day_window(): void
    {
        $factory = app(PlanAdherenceBaselineFactory::class);
        $baseline = $factory->forUser($this->user, 0);

        $this->assertSame('last 30 days', $baseline->label);
        $this->assertSame(30, PlanAdherenceBaselineFactory::BASELINE_DAYS);
        // Period is half-open and spans 30 days.
        $this->assertSame(30 * 86400, $baseline->period->durationSeconds());
    }

    public function test_builder_min_sample_constant_is_five_reviewed(): void
    {
        $this->assertSame(5, PlanAdherenceBuilder::MIN_REVIEWED_SAMPLE);
    }

    public function test_livewire_panel_renders_plan_adherence_section(): void
    {
        // Seed enough to render the sufficient-sample copy.
        for ($i = 0; $i < 6; $i++) {
            $exec = $this->closedExecutionWithinWindow($i, plannedEntry: '100', plannedStop: '95');
            $this->attachReview($exec, PlanAdherenceAnswer::Yes);
        }

        $this->actingAs($this->user);

        Livewire::test(WorkflowReflectionInsights::class)
            ->assertSeeHtml('Plan adherence — last 30 days')
            ->assertSeeHtml('Marked plan adherence as &quot;yes&quot; on 6 of 6 reviewed trades (100%)');
    }

    private function card(): PlanAdherenceCard
    {
        $this->actingAs($this->user);
        $cards = app(InsightService::class)->forPlanAdherence($this->user);
        $this->assertCount(1, $cards);
        $this->assertInstanceOf(PlanAdherenceCard::class, $cards[0]);

        return $cards[0];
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

    /**
     * Shifts each successive execution by 1 hour so closed_at values are unique
     * and all comfortably inside the 30-day rolling window.
     */
    private function closedExecutionWithinWindow(
        int $index,
        ?string $plannedEntry = null,
        ?string $plannedStop = null,
    ): StrategyExecution {
        $closedAt = CarbonImmutable::now()->subDays(2)->subHours($index);

        return $this->closedExecutionAt($closedAt, $plannedEntry, $plannedStop);
    }

    private function closedExecutionAt(
        CarbonImmutable $closedAt,
        ?string $plannedEntry = null,
        ?string $plannedStop = null,
    ): StrategyExecution {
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
            'planned_at'            => $closedAt->subHour(),
            'opened_at'             => $closedAt->subMinutes(30),
            'closed_at'             => $closedAt,
        ]);
    }

    private function attachReview(StrategyExecution $exec, PlanAdherenceAnswer $followedPlan): void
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
    }
}
