<?php

namespace App\Domain\Ledger\Models;

use App\Domain\Ledger\Exceptions\LedgerRecordImmutableException;
use App\Domain\Validation\Enums\DeployVerdict;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyThesis;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One graded study in the Trader Learning Ledger (Pillar 1) — the declared thesis joined to the
 * realized verdict, written once per locked study and **immutable thereafter**. The append-only
 * discipline is what keeps the calibration mirror honest, so mutation is blocked here, not by
 * convention. Pillar 1's aggregates (calibration / edge profile / read accuracy) read these rows.
 */
class LearningLedgerRecord extends Model
{
    protected $fillable = [
        'strategy_definition_id', 'strategy_thesis_id', 'user_id',
        'edge_thesis', 'overall', 'confidence_before', 'confidence_after', 'trade_count',
        'net_return_pct', 'win_rate_pct', 'profit_factor',
        'declared', 'actual', 'rows', 'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'edge_thesis' => EdgeThesis::class,
            'overall' => DeployVerdict::class,
            'confidence_before' => 'integer',
            'confidence_after' => 'integer',
            'trade_count' => 'integer',
            'net_return_pct' => 'decimal:2',
            'win_rate_pct' => 'decimal:2',
            'profit_factor' => 'decimal:2',
            'declared' => 'array',
            'actual' => 'array',
            'rows' => 'array',
            'recorded_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LedgerRecordImmutableException('A learning-ledger record is immutable (append-only) and cannot be edited.');
        });
    }

    /** @return BelongsTo<StrategyDefinition, $this> */
    public function strategy(): BelongsTo
    {
        return $this->belongsTo(StrategyDefinition::class, 'strategy_definition_id');
    }

    /** @return BelongsTo<StrategyThesis, $this> */
    public function thesis(): BelongsTo
    {
        return $this->belongsTo(StrategyThesis::class, 'strategy_thesis_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
