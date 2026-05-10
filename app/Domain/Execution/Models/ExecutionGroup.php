<?php

namespace App\Domain\Execution\Models;

use App\Domain\Strategy\Models\StrategyVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExecutionGroup extends Model
{
    protected $table = 'execution_groups';

    protected $fillable = [
        'user_id',
        'strategy_version_id',
        'label',
        'notes',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function strategyVersion(): BelongsTo
    {
        return $this->belongsTo(StrategyVersion::class);
    }

    public function executions(): HasMany
    {
        return $this->hasMany(StrategyExecution::class)->orderBy('planned_at');
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(\App\Domain\Journal\Models\JournalEntry::class, 'execution_group_id')->orderBy('created_at');
    }
}
