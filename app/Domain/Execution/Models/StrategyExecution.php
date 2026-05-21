<?php

namespace App\Domain\Execution\Models;

use App\Domain\AI\Models\AiInsight;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\MarketRegime;
use App\Domain\Execution\Enums\SessionType;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class StrategyExecution extends Model
{
    protected $table = 'strategy_executions';

    protected $fillable = [
        'user_id',
        'strategy_version_id',
        'execution_group_id',
        'symbol',
        'market',
        'direction',
        'session_type',
        'market_regime',
        'execution_environment',
        'backtest_run_id',
        'import_batch_id',
        'imported_from',
        'planned_quantity',
        'planned_entry',
        'planned_stop',
        'planned_target',
        'realized_pnl',
        'realized_r',
        'status',
        'planned_at',
        'opened_at',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'market'                => Market::class,
            'direction'             => Direction::class,
            'session_type'          => SessionType::class,
            'market_regime'         => MarketRegime::class,
            'execution_environment' => ExecutionEnvironment::class,
            'status'                => ExecutionStatus::class,
            'planned_quantity'      => 'decimal:8',
            'planned_entry'         => 'decimal:8',
            'planned_stop'          => 'decimal:8',
            'planned_target'        => 'decimal:8',
            'realized_pnl'          => 'decimal:8',
            'realized_r'            => 'decimal:2',
            'planned_at'            => 'datetime',
            'opened_at'             => 'datetime',
            'closed_at'             => 'datetime',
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

    public function executionGroup(): BelongsTo
    {
        return $this->belongsTo(ExecutionGroup::class);
    }

    public function legs(): HasMany
    {
        return $this->hasMany(TradeLeg::class)->orderBy('executed_at');
    }

    public function journalEntry(): HasOne
    {
        return $this->hasOne(JournalEntry::class);
    }

    public function executionReview(): HasOne
    {
        return $this->hasOne(ExecutionReview::class);
    }

    public function aiInsights(): HasMany
    {
        return $this->hasMany(AiInsight::class)->orderByDesc('generated_at');
    }

    public function behavioralSignals(): HasMany
    {
        return $this->hasMany(BehavioralSignal::class);
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(ExecutionEvidence::class)->orderBy('captured_at');
    }
}
