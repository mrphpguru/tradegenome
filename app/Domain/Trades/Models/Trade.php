<?php

namespace App\Domain\Trades\Models;

use App\Domain\Media\Models\TradeScreenshot;
use App\Domain\Trades\Enums\Market;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Legacy model. journal_entries was repointed to strategy_executions in Phase 4.5,
 * so the journalEntry() relation no longer exists here. Screenshots remain attached
 * to trades until Phase 5 cutover.
 */
class Trade extends Model
{
    protected $table = 'trades';

    protected $fillable = [
        'user_id',
        'symbol',
        'market',
        'side',
        'quantity',
        'entry_price',
        'exit_price',
        'stop_loss',
        'take_profit',
        'pnl',
        'status',
        'opened_at',
        'closed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'market'       => Market::class,
            'side'         => TradeSide::class,
            'status'       => TradeStatus::class,
            'quantity'     => 'decimal:8',
            'entry_price'  => 'decimal:8',
            'exit_price'   => 'decimal:8',
            'stop_loss'    => 'decimal:8',
            'take_profit'  => 'decimal:8',
            'pnl'          => 'decimal:8',
            'opened_at'    => 'datetime',
            'closed_at'    => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function screenshots(): HasMany
    {
        return $this->hasMany(TradeScreenshot::class)->orderByDesc('created_at');
    }
}
