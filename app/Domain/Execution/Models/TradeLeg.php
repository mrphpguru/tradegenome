<?php

namespace App\Domain\Execution\Models;

use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeLeg extends Model
{
    protected $table = 'trade_legs';

    protected $fillable = [
        'strategy_execution_id',
        'kind',
        'side',
        'quantity',
        'price',
        'fees',
        'fees_pending',
        'executed_at',
        'broker_order_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'kind'        => LegKind::class,
            'side'        => LegSide::class,
            'quantity'    => 'decimal:8',
            'price'       => 'decimal:8',
            'fees'        => 'decimal:8',
            'fees_pending' => 'boolean',
            'executed_at' => 'datetime',
        ];
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(StrategyExecution::class, 'strategy_execution_id');
    }
}
