<?php

namespace App\Domain\Validation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved backtest run for a strategy (latest only — re-running overwrites). Lets the Backtest
 * tab render a previously-computed result without re-running the engine; `config_fingerprint`
 * is compared against the current configuration to detect when criteria changed.
 */
class StrategyBacktest extends Model
{
    protected $fillable = [
        'strategy_definition_id', 'config_fingerprint', 'from_date', 'to_date', 'granularity',
        'capital', 'brokerage', 'exchange_bps', 'stt_bps', 'slippage_bps',
        'strategy_updated_at', 'result', 'summary_json', 'ran_at',
    ];

    protected $casts = [
        'from_date' => 'date',
        'to_date' => 'date',
        'capital' => 'float',
        'brokerage' => 'float',
        'exchange_bps' => 'float',
        'stt_bps' => 'float',
        'slippage_bps' => 'float',
        'strategy_updated_at' => 'datetime',
        'summary_json' => 'array',
        'ran_at' => 'datetime',
    ];

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(StrategyDefinition::class, 'strategy_definition_id');
    }
}
