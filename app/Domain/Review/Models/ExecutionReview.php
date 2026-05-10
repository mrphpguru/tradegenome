<?php

namespace App\Domain\Review\Models;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExecutionReview extends Model
{
    protected $table = 'execution_reviews';

    protected $fillable = [
        'user_id',
        'strategy_execution_id',
        'strategy_version_id',
        'journal_entry_id',
        'current_version_id',
        'status',
        'first_submitted_at',
        'last_submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ExecutionReviewStatus::class,
            'first_submitted_at' => 'datetime',
            'last_submitted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(StrategyExecution::class, 'strategy_execution_id');
    }

    public function strategyVersion(): BelongsTo
    {
        return $this->belongsTo(StrategyVersion::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(ExecutionReviewVersion::class, 'current_version_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(ExecutionReviewVersion::class)->orderBy('version_number');
    }
}
