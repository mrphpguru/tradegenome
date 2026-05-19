<?php

namespace App\Domain\Migration\Models;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Trades\Models\Trade;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit-log row mapping one legacy trade to its migrated execution.
 *
 * Kept forever (see docs/LEGACY_CUTOVER.md §10). The `trade()` relation
 * returns null after the legacy `trades` table is dropped in step 5h —
 * by design.
 */
class LegacyTradeMigration extends Model
{
    protected $table = 'legacy_trade_migrations';

    protected $fillable = [
        'user_id',
        'legacy_trade_id',
        'strategy_execution_id',
        'migrated_at',
        'validated_at',
        'replay_pnl_diff',
    ];

    protected function casts(): array
    {
        return [
            'migrated_at'     => 'datetime',
            'validated_at'    => 'datetime',
            'replay_pnl_diff' => 'decimal:8',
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

    /**
     * Legacy trade, if it still exists. Returns null after the `trades`
     * table is dropped in step 5h.
     */
    public function trade(): BelongsTo
    {
        return $this->belongsTo(Trade::class, 'legacy_trade_id');
    }
}
