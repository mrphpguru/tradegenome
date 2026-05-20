<?php

namespace App\Domain\Seeds\Fixtures;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Enums\RepeatSetupAnswer;
use App\Domain\Review\Enums\ReviewEmotion;
use App\Domain\Review\Enums\ReviewMistakeType;
use App\Domain\Review\Enums\ReviewStrengthType;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Seeds\Support\ProvenanceRecorder;
use Carbon\CarbonImmutable;

final class ReviewFixture
{
    public function __construct(private readonly ProvenanceRecorder $recorder)
    {
    }

    public function create(
        StrategyExecution $execution,
        CarbonImmutable $submittedAt,
        PlanAdherenceAnswer $followedPlan,
        RepeatSetupAnswer $wouldRepeat,
        int $confidenceBefore,
        int $confidenceAfter,
        int $executionQuality,
        int $discipline,
        ReviewEmotion $dominantEmotion,
        int $emotionIntensity,
        ReviewMistakeType $mistakeType,
        ?ReviewStrengthType $strengthType,
        ?string $biggestMistake,
        ?string $lessonLearned,
        string $scenario,
        string $persona,
        array $payload = [],
    ): ExecutionReview {
        $review = ExecutionReview::query()->create([
            'user_id'              => $execution->user_id,
            'strategy_execution_id'=> $execution->id,
            'strategy_version_id'  => $execution->strategy_version_id,
            'status'               => ExecutionReviewStatus::Submitted->value,
            'first_submitted_at'   => $submittedAt,
            'last_submitted_at'    => $submittedAt,
            'created_at'           => $submittedAt,
            'updated_at'           => $submittedAt,
        ]);

        $version = ExecutionReviewVersion::query()->create([
            'execution_review_id'     => $review->id,
            'version_number'          => 1,
            'followed_plan'           => $followedPlan->value,
            'would_repeat_setup'      => $wouldRepeat->value,
            'confidence_before_trade' => $confidenceBefore,
            'confidence_after_trade'  => $confidenceAfter,
            'execution_quality_score' => $executionQuality,
            'discipline_score'        => $discipline,
            'dominant_emotion'        => $dominantEmotion->value,
            'emotion_intensity'       => $emotionIntensity,
            'biggest_mistake_type'    => $mistakeType->value,
            'biggest_strength_type'   => $strengthType?->value,
            'biggest_mistake'         => $biggestMistake,
            'lesson_learned'          => $lessonLearned,
            'submitted_at'            => $submittedAt,
            'created_at'              => $submittedAt,
            'updated_at'              => $submittedAt,
        ]);

        $review->forceFill(['current_version_id' => $version->id])->save();

        $this->recorder->record($review, $scenario, $persona, $payload, $submittedAt);
        $this->recorder->record($version, $scenario, $persona, $payload, $submittedAt);

        return $review;
    }
}
