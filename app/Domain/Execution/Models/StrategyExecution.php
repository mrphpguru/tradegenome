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

    /** Who opened a broker trade (docs/AiBot/TradeGenomeSentinel/101 §3): null = by hand, or Sentinel after a ▶ Place + PIN, or Auto. */
    public const OPENED_BY = ['one_click', 'auto'];

    protected $fillable = [
        'user_id',
        'strategy_version_id',
        'execution_group_id',
        'trade_plan_id',
        'symbol',
        'market',
        'currency',
        'direction',
        'session_type',
        'market_regime',
        'execution_environment',
        'backtest_run_id',
        'import_batch_id',
        'imported_from',
        'funding_wallet',
        'sentinel_setup',
        'sentinel_setup_key',
        'opened_by',
        'dedup_key',
        'planned_quantity',
        'planned_entry',
        'planned_stop',
        'planned_target',
        'realized_pnl',
        'realized_r',
        'mfe_points',
        'mae_points',
        'mfe_percent',
        'mae_percent',
        'mfe_r',
        'mae_r',
        'excursion_computed_at',
        'entry_archetype',
        'entry_archetype_version',
        'entry_support',
        'entry_resistance',
        'entry_clarity',
        'entry_dte',
        'entry_capture_id',
        'entry_stamped_at',
        'status',
        'planned_at',
        'opened_at',
        'closed_at',
        'voided_at',
        'void_reason',
        'time_basis',
        'plan_recorded',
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
            'mfe_points'            => 'decimal:8',
            'mae_points'            => 'decimal:8',
            'mfe_percent'           => 'decimal:4',
            'mae_percent'           => 'decimal:4',
            'mfe_r'                 => 'decimal:2',
            'mae_r'                 => 'decimal:2',
            'excursion_computed_at' => 'datetime',
            'entry_support'         => 'decimal:4',
            'entry_resistance'      => 'decimal:4',
            'entry_clarity'         => 'decimal:4',
            'entry_dte'             => 'integer',
            'entry_capture_id'      => 'integer',
            'entry_stamped_at'      => 'datetime',
            'planned_at'            => 'datetime',
            'opened_at'             => 'datetime',
            'closed_at'             => 'datetime',
            'voided_at'             => 'datetime',
        ];
    }

    public const TIME_BASIS_UTC = 'utc';
    public const PLAN_RECORDED_AFTER_TRADE = 'after_trade';
    public const PLAN_RECORDED_AT_ENTRY = 'at_entry';

    /**
     * A timestamp of this execution or its legs as the trader reads it: converted to the trader's timezone when the
     * execution's times are verified UTC (time_basis = utc); legacy rows (basis unverified, see the timestamp audit)
     * are returned exactly as stored, as every surface showed them before.
     */
    public function localTime(?\Carbon\CarbonInterface $at): ?\Carbon\CarbonInterface
    {
        if ($at === null || $this->time_basis !== self::TIME_BASIS_UTC) {
            return $at;
        }

        return $at->copy()->setTimezone($this->user?->timezone ?? config('app.timezone', 'UTC'));
    }

    public function currencyLabel(): string
    {
        return $this->currency ?? 'INR';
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

    public function tradePlan(): BelongsTo
    {
        return $this->belongsTo(\App\Domain\Preparation\Models\TradePlan::class);
    }

    public function checklist(): HasOne
    {
        return $this->hasOne(\App\Domain\Preparation\Models\ExecutionChecklist::class);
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
