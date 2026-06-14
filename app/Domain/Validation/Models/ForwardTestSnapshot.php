<?php

namespace App\Domain\Validation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One append-only daily forward-performance record (Validation context, FT-1). Keyed uniquely
 * on (forward_test_id, as_of_date) so the daily advance is idempotent. This is the durable
 * history — it preserves what was observed each day even if candles are later corrected.
 */
class ForwardTestSnapshot extends Model
{
    public const UPDATED_AT = null; // append-only; created_at only

    protected $fillable = [
        'forward_test_id', 'as_of_date', 'bars_evaluated', 'signals_to_date',
        'trades_completed', 'win_rate_pct', 'profit_factor', 'open_position', 'gross_capital', 'net_capital',
        'net_return_pct', 'net_max_drawdown_pct', 'deviation',
    ];

    protected function casts(): array
    {
        return [
            'as_of_date' => 'date',
            'bars_evaluated' => 'integer',
            'signals_to_date' => 'integer',
            'trades_completed' => 'integer',
            'win_rate_pct' => 'decimal:2',
            'profit_factor' => 'decimal:2',
            'open_position' => 'array',
            'gross_capital' => 'decimal:2',
            'net_capital' => 'decimal:2',
            'net_return_pct' => 'decimal:4',
            'net_max_drawdown_pct' => 'decimal:4',
            'deviation' => 'array',
        ];
    }

    /** @return BelongsTo<ForwardTest, $this> */
    public function forwardTest(): BelongsTo
    {
        return $this->belongsTo(ForwardTest::class);
    }
}
