<?php

namespace App\Domain\Behavior\Models;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BehavioralSignal extends Model
{
    protected $table = 'behavioral_signals';

    protected $fillable = [
        'user_id',
        'strategy_execution_id',
        'execution_group_id',
        'strategy_version_id',
        'journal_entry_id',
        'type',
        'tier',
        'category',
        'source',
        'detection_mode',
        'status',
        'confidence',
        'severity',
        'evidence',
        'artifact_hash',
        'rule_key',
        'rule_version',
        'detected_at',
        'confirmed_at',
        'rejected_at',
        'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => BehavioralSignalType::class,
            'tier' => BehavioralSignalTier::class,
            'category' => BehavioralSignalCategory::class,
            'source' => BehavioralSignalSource::class,
            'detection_mode' => BehavioralSignalDetectionMode::class,
            'status' => BehavioralSignalStatus::class,
            'confidence' => 'decimal:2',
            'severity' => BehavioralSignalSeverity::class,
            'evidence' => 'array',
            'detected_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'rejected_at' => 'datetime',
            'superseded_at' => 'datetime',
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

    public function executionGroup(): BelongsTo
    {
        return $this->belongsTo(ExecutionGroup::class);
    }

    public function strategyVersion(): BelongsTo
    {
        return $this->belongsTo(StrategyVersion::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
