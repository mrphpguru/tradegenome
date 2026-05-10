<?php

namespace App\Domain\Review\Models;

use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Enums\RepeatSetupAnswer;
use App\Domain\Review\Enums\ReviewEmotion;
use App\Domain\Review\Enums\ReviewMistakeType;
use App\Domain\Review\Enums\ReviewStrengthType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExecutionReviewVersion extends Model
{
    protected $table = 'execution_review_versions';

    protected $fillable = [
        'execution_review_id',
        'version_number',
        'followed_plan',
        'would_repeat_setup',
        'confidence_before_trade',
        'confidence_after_trade',
        'execution_quality_score',
        'discipline_score',
        'dominant_emotion',
        'emotion_intensity',
        'biggest_mistake_type',
        'biggest_strength_type',
        'signal_responses',
        'biggest_mistake',
        'biggest_strength',
        'lesson_learned',
        'improvement_intent',
        'freeform_reflection',
        'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'followed_plan' => PlanAdherenceAnswer::class,
            'would_repeat_setup' => RepeatSetupAnswer::class,
            'confidence_before_trade' => 'integer',
            'confidence_after_trade' => 'integer',
            'execution_quality_score' => 'integer',
            'discipline_score' => 'integer',
            'dominant_emotion' => ReviewEmotion::class,
            'emotion_intensity' => 'integer',
            'biggest_mistake_type' => ReviewMistakeType::class,
            'biggest_strength_type' => ReviewStrengthType::class,
            'signal_responses' => 'array',
            'submitted_at' => 'datetime',
        ];
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(ExecutionReview::class, 'execution_review_id');
    }
}
