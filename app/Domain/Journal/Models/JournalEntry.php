<?php

namespace App\Domain\Journal\Models;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Journal\Enums\EmotionState;
use App\Domain\Journal\Enums\SetupType;
use App\Domain\Review\Models\ExecutionReview;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class JournalEntry extends Model
{
    protected $table = 'journal_entries';

    protected $fillable = [
        'strategy_execution_id',
        'execution_group_id',
        'setup_type',
        'confidence_rating',
        'emotion_before',
        'emotion_after',
        'execution_notes',
        'mistakes',
        'lessons',
    ];

    protected function casts(): array
    {
        return [
            'setup_type'        => SetupType::class,
            'emotion_before'    => EmotionState::class,
            'emotion_after'     => EmotionState::class,
            'confidence_rating' => 'integer',
        ];
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(StrategyExecution::class, 'strategy_execution_id');
    }

    public function executionGroup(): BelongsTo
    {
        return $this->belongsTo(\App\Domain\Execution\Models\ExecutionGroup::class, 'execution_group_id');
    }

    public function executionReview(): HasOne
    {
        return $this->hasOne(ExecutionReview::class);
    }
}
