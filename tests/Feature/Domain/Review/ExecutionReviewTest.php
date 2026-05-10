<?php

namespace Tests\Feature\Domain\Review;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Actions\SubmitExecutionReviewAction;
use App\Domain\Review\DTOs\ExecutionReviewData;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Enums\RepeatSetupAnswer;
use App\Domain\Review\Enums\ReviewEmotion;
use App\Domain\Review\Enums\ReviewMistakeType;
use App\Domain\Review\Enums\ReviewStrengthType;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class ExecutionReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_submitting_review_creates_review_identity_and_first_version(): void
    {
        $execution = $this->execution();
        $submittedAt = CarbonImmutable::parse('2026-05-10 16:00:00');

        $review = app(SubmitExecutionReviewAction::class)($execution, new ExecutionReviewData(
            followedPlan: PlanAdherenceAnswer::Partially,
            wouldRepeatSetup: RepeatSetupAnswer::OnlyWithChanges,
            confidenceBeforeTrade: 4,
            confidenceAfterTrade: 2,
            executionQualityScore: 3,
            disciplineScore: 2,
            dominantEmotion: ReviewEmotion::Frustrated,
            emotionIntensity: 4,
            biggestMistakeType: ReviewMistakeType::Sizing,
            biggestStrengthType: ReviewStrengthType::RiskControl,
            signalResponses: [
                [
                    'signal_type' => 'oversized_position',
                    'trader_response' => 'confirmed',
                    'note' => 'I knowingly exceeded the plan.',
                ],
            ],
            lessonLearned: 'Respect the planned size.',
            submittedAt: $submittedAt,
        ));

        $review->load('currentVersion', 'versions');

        $this->assertSame($execution->user_id, $review->user_id);
        $this->assertSame($execution->id, $review->strategy_execution_id);
        $this->assertSame($execution->strategy_version_id, $review->strategy_version_id);
        $this->assertSame(ExecutionReviewStatus::Submitted, $review->status);
        $this->assertCount(1, $review->versions);
        $this->assertSame(1, $review->currentVersion->version_number);
        $this->assertSame(PlanAdherenceAnswer::Partially, $review->currentVersion->followed_plan);
        $this->assertSame(ReviewEmotion::Frustrated, $review->currentVersion->dominant_emotion);
        $this->assertSame('oversized_position', $review->currentVersion->signal_responses[0]['signal_type']);
        $this->assertTrue($submittedAt->equalTo($review->first_submitted_at));
        $this->assertTrue($submittedAt->equalTo($review->last_submitted_at));
    }

    public function test_resubmitting_review_appends_version_and_preserves_previous_reflection(): void
    {
        $execution = $this->execution();
        $action = app(SubmitExecutionReviewAction::class);

        $first = $action($execution, new ExecutionReviewData(
            followedPlan: PlanAdherenceAnswer::No,
            confidenceAfterTrade: 1,
            lessonLearned: 'Immediate reaction.',
            submittedAt: CarbonImmutable::parse('2026-05-10 16:00:00'),
        ));

        $second = $action($execution, new ExecutionReviewData(
            followedPlan: PlanAdherenceAnswer::Partially,
            confidenceAfterTrade: 3,
            lessonLearned: 'Next-day reflection was calmer.',
            submittedAt: CarbonImmutable::parse('2026-05-11 09:00:00'),
        ));

        $versions = ExecutionReviewVersion::query()
            ->where('execution_review_id', $second->id)
            ->orderBy('version_number')
            ->get();

        $second->load('currentVersion');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(ExecutionReviewStatus::Revised, $second->status);
        $this->assertCount(2, $versions);
        $this->assertSame('Immediate reaction.', $versions[0]->lesson_learned);
        $this->assertSame('Next-day reflection was calmer.', $versions[1]->lesson_learned);
        $this->assertSame(2, $second->currentVersion->version_number);
    }

    public function test_review_can_preserve_contradiction_with_behavioral_signal(): void
    {
        $execution = $this->execution();

        $review = app(SubmitExecutionReviewAction::class)($execution, new ExecutionReviewData(
            followedPlan: PlanAdherenceAnswer::Yes,
            signalResponses: [
                [
                    'signal_type' => 'oversized_position',
                    'trader_response' => 'rejected',
                    'note' => 'I considered the added size part of the amended plan.',
                ],
            ],
            submittedAt: CarbonImmutable::parse('2026-05-10 16:00:00'),
        ));

        $review->load('currentVersion');

        $this->assertSame(PlanAdherenceAnswer::Yes, $review->currentVersion->followed_plan);
        $this->assertSame('oversized_position', $review->currentVersion->signal_responses[0]['signal_type']);
        $this->assertSame('rejected', $review->currentVersion->signal_responses[0]['trader_response']);
    }

    public function test_review_scores_must_be_between_one_and_five(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Review score [discipline_score] must be between 1 and 5.');

        app(SubmitExecutionReviewAction::class)($this->execution(), new ExecutionReviewData(
            disciplineScore: 6,
        ));
    }

    public function test_signal_responses_must_be_a_list(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Signal responses must be a list.');

        app(SubmitExecutionReviewAction::class)($this->execution(), new ExecutionReviewData(
            signalResponses: ['signal_type' => 'oversized_position'],
        ));
    }

    private function execution(): StrategyExecution
    {
        $user = User::factory()->create();
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name' => 'Review Strategy',
        ]);
        $version = StrategyVersion::create([
            'strategy_id' => $strategy->id,
            'version_number' => 1,
            'is_active' => true,
            'effective_from' => now(),
        ]);

        return StrategyExecution::create([
            'user_id' => $user->id,
            'strategy_version_id' => $version->id,
            'symbol' => 'TEST',
            'market' => Market::MCX->value,
            'direction' => Direction::Long->value,
            'status' => ExecutionStatus::Closed->value,
            'planned_at' => CarbonImmutable::parse('2026-05-10 09:00:00'),
            'opened_at' => CarbonImmutable::parse('2026-05-10 09:15:00'),
            'closed_at' => CarbonImmutable::parse('2026-05-10 15:30:00'),
        ]);
    }
}
