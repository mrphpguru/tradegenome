<?php

namespace App\Domain\Review\DTOs;

use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Enums\RepeatSetupAnswer;
use App\Domain\Review\Enums\ReviewEmotion;
use App\Domain\Review\Enums\ReviewMistakeType;
use App\Domain\Review\Enums\ReviewStrengthType;
use Carbon\CarbonImmutable;

final readonly class ExecutionReviewData
{
    public function __construct(
        public ?int $journalEntryId = null,
        public ?PlanAdherenceAnswer $followedPlan = null,
        public ?RepeatSetupAnswer $wouldRepeatSetup = null,
        public ?int $confidenceBeforeTrade = null,
        public ?int $confidenceAfterTrade = null,
        public ?int $executionQualityScore = null,
        public ?int $disciplineScore = null,
        public ?ReviewEmotion $dominantEmotion = null,
        public ?int $emotionIntensity = null,
        public ?ReviewMistakeType $biggestMistakeType = null,
        public ?ReviewStrengthType $biggestStrengthType = null,
        public ?array $signalResponses = null,
        public ?string $biggestMistake = null,
        public ?string $biggestStrength = null,
        public ?string $lessonLearned = null,
        public ?string $improvementIntent = null,
        public ?string $freeformReflection = null,
        public ?CarbonImmutable $submittedAt = null,
    ) {
    }

    public function versionAttributes(): array
    {
        return [
            'followed_plan' => $this->followedPlan?->value,
            'would_repeat_setup' => $this->wouldRepeatSetup?->value,
            'confidence_before_trade' => $this->confidenceBeforeTrade,
            'confidence_after_trade' => $this->confidenceAfterTrade,
            'execution_quality_score' => $this->executionQualityScore,
            'discipline_score' => $this->disciplineScore,
            'dominant_emotion' => $this->dominantEmotion?->value,
            'emotion_intensity' => $this->emotionIntensity,
            'biggest_mistake_type' => $this->biggestMistakeType?->value,
            'biggest_strength_type' => $this->biggestStrengthType?->value,
            'signal_responses' => $this->signalResponses,
            'biggest_mistake' => $this->biggestMistake,
            'biggest_strength' => $this->biggestStrength,
            'lesson_learned' => $this->lessonLearned,
            'improvement_intent' => $this->improvementIntent,
            'freeform_reflection' => $this->freeformReflection,
            'submitted_at' => $this->submittedAt ?? CarbonImmutable::now(),
        ];
    }
}
