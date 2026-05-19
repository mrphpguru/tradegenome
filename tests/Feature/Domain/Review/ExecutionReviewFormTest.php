<?php

namespace Tests\Feature\Domain\Review;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Enums\RepeatSetupAnswer;
use App\Domain\Review\Enums\ReviewEmotion;
use App\Domain\Review\Enums\ReviewMistakeType;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Executions\ExecutionReviewForm;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ExecutionReviewFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_page_renders_for_closed_execution(): void
    {
        $user = User::factory()->create();
        $execution = $this->execution($user, ExecutionStatus::Closed);

        $response = $this->actingAs($user)->get(route('executions.review', $execution));

        $response->assertOk()->assertSee('Reflect on');
    }

    public function test_review_page_404s_for_non_closed_execution(): void
    {
        $user = User::factory()->create();
        $open = $this->execution($user, ExecutionStatus::Open);

        $this->actingAs($user)
            ->get(route('executions.review', $open))
            ->assertNotFound();
    }

    public function test_review_page_forbids_other_users(): void
    {
        $owner   = User::factory()->create();
        $other   = User::factory()->create();
        $execution = $this->execution($owner, ExecutionStatus::Closed);

        $this->actingAs($other)
            ->get(route('executions.review', $execution))
            ->assertForbidden();
    }

    public function test_submit_creates_first_version_with_full_payload(): void
    {
        $user = User::factory()->create();
        $execution = $this->execution($user, ExecutionStatus::Closed);

        $this->actingAs($user);

        Livewire::test(ExecutionReviewForm::class, ['execution' => $execution])
            ->set('followed_plan', PlanAdherenceAnswer::Partially->value)
            ->set('would_repeat_setup', RepeatSetupAnswer::OnlyWithChanges->value)
            ->set('confidence_before_trade', 4)
            ->set('confidence_after_trade', 2)
            ->set('execution_quality_score', 3)
            ->set('discipline_score', 3)
            ->set('dominant_emotion', ReviewEmotion::Frustrated->value)
            ->set('emotion_intensity', 4)
            ->set('biggest_mistake_type', ReviewMistakeType::Sizing->value)
            ->set('lesson_learned', 'Cut size next time.')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('executions.show', $execution));

        $review = ExecutionReview::query()
            ->where('strategy_execution_id', $execution->id)
            ->with('currentVersion', 'versions')
            ->firstOrFail();

        $this->assertSame(ExecutionReviewStatus::Submitted, $review->status);
        $this->assertCount(1, $review->versions);
        $this->assertSame(1, $review->currentVersion->version_number);
        $this->assertSame(PlanAdherenceAnswer::Partially, $review->currentVersion->followed_plan);
        $this->assertSame(ReviewEmotion::Frustrated, $review->currentVersion->dominant_emotion);
        $this->assertSame(3, $review->currentVersion->discipline_score);
        $this->assertSame('Cut size next time.', $review->currentVersion->lesson_learned);
    }

    public function test_resubmit_appends_a_revised_version(): void
    {
        $user = User::factory()->create();
        $execution = $this->execution($user, ExecutionStatus::Closed);

        $this->actingAs($user);

        Livewire::test(ExecutionReviewForm::class, ['execution' => $execution])
            ->set('lesson_learned', 'first pass')
            ->call('submit');

        Livewire::test(ExecutionReviewForm::class, ['execution' => $execution->refresh()])
            ->assertSet('lesson_learned', 'first pass') // hydrates from currentVersion
            ->set('lesson_learned', 'second pass')
            ->call('submit');

        $review = ExecutionReview::query()
            ->where('strategy_execution_id', $execution->id)
            ->with('versions', 'currentVersion')
            ->firstOrFail();

        $this->assertSame(ExecutionReviewStatus::Revised, $review->status);
        $this->assertCount(2, $review->versions);
        $this->assertSame('second pass', $review->currentVersion->lesson_learned);
        $this->assertSame('first pass', $review->versions->firstWhere('version_number', 1)->lesson_learned);
    }

    public function test_toggle_field_clears_enum_when_clicked_twice(): void
    {
        $user = User::factory()->create();
        $execution = $this->execution($user, ExecutionStatus::Closed);

        $this->actingAs($user);

        Livewire::test(ExecutionReviewForm::class, ['execution' => $execution])
            ->call('toggleField', 'followed_plan', PlanAdherenceAnswer::Yes->value)
            ->assertSet('followed_plan', PlanAdherenceAnswer::Yes->value)
            ->call('toggleField', 'followed_plan', PlanAdherenceAnswer::Yes->value)
            ->assertSet('followed_plan', null)
            // submitting with null should not trigger the "empty string vs enum" bug
            ->call('submit')
            ->assertHasNoErrors();
    }

    public function test_signal_response_persists_in_expected_shape(): void
    {
        $user = User::factory()->create();
        $execution = $this->execution($user, ExecutionStatus::Closed);

        $signal = BehavioralSignal::create([
            'user_id'              => $user->id,
            'strategy_execution_id'=> $execution->id,
            'strategy_version_id'  => $execution->strategy_version_id,
            'type'                 => BehavioralSignalType::OversizedPosition->value,
            'tier'                 => BehavioralSignalTier::Mechanical->value,
            'category'             => BehavioralSignalCategory::PositionManagement->value,
            'source'               => BehavioralSignalSource::TradeLegs->value,
            'detection_mode'       => BehavioralSignalDetectionMode::Automatic->value,
            'status'               => BehavioralSignalStatus::Detected->value,
            'confidence'           => '0.95',
            'severity'             => BehavioralSignalSeverity::High->value,
            'evidence'             => [],
            'detected_at'          => CarbonImmutable::parse('2026-05-10 11:00:00'),
        ]);

        $this->actingAs($user);

        Livewire::test(ExecutionReviewForm::class, ['execution' => $execution])
            ->call('setSignalResponse', BehavioralSignalType::OversizedPosition->value, 'rejected')
            ->set('signal_responses.'.BehavioralSignalType::OversizedPosition->value.'.note', 'Plan was amended live.')
            ->call('submit')
            ->assertHasNoErrors();

        $review = ExecutionReview::query()
            ->where('strategy_execution_id', $execution->id)
            ->with('currentVersion')
            ->firstOrFail();

        $stored = $review->currentVersion->signal_responses;

        $this->assertIsArray($stored);
        $this->assertCount(1, $stored);
        $this->assertSame(BehavioralSignalType::OversizedPosition->value, $stored[0]['signal_type']);
        $this->assertSame('rejected', $stored[0]['trader_response']);
        $this->assertSame('Plan was amended live.', $stored[0]['note']);
    }

    public function test_workspace_banner_links_to_review_route(): void
    {
        $user = User::factory()->create();
        $execution = $this->execution($user, ExecutionStatus::Closed);

        $this->actingAs($user)
            ->get(route('executions.show', $execution))
            ->assertOk()
            ->assertSee(route('executions.review', $execution), escape: false);
    }

    public function test_score_validation_rejects_out_of_range(): void
    {
        $user = User::factory()->create();
        $execution = $this->execution($user, ExecutionStatus::Closed);

        $this->actingAs($user);

        Livewire::test(ExecutionReviewForm::class, ['execution' => $execution])
            ->set('discipline_score', 9)
            ->call('submit')
            ->assertHasErrors(['discipline_score']);
    }

    private function execution(User $user, ExecutionStatus $status): StrategyExecution
    {
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name'    => 'Test Strategy',
        ]);
        $version = StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);

        return StrategyExecution::create([
            'user_id'              => $user->id,
            'strategy_version_id'  => $version->id,
            'symbol'               => 'NIFTY',
            'market'               => Market::NSE->value,
            'direction'            => Direction::Long->value,
            'status'               => $status->value,
            'planned_quantity'     => '50.00000000',
            'planned_entry'        => '24000.00000000',
            'planned_stop'         => '23900.00000000',
            'planned_target'       => '24300.00000000',
            'realized_pnl'         => $status === ExecutionStatus::Closed ? '1500.00000000' : null,
            'realized_r'           => $status === ExecutionStatus::Closed ? '1.50' : null,
            'planned_at'           => CarbonImmutable::parse('2026-05-10 09:00:00'),
            'opened_at'            => $status === ExecutionStatus::Planned ? null : CarbonImmutable::parse('2026-05-10 09:15:00'),
            'closed_at'            => $status === ExecutionStatus::Closed ? CarbonImmutable::parse('2026-05-10 15:30:00') : null,
        ]);
    }
}
