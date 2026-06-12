<?php

namespace App\Domain\MarketData\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One detected OI pattern at a captured frame, with its realized forward outcome
 * (MD-3 Phase 4C). The unit of historical pattern evidence.
 */
class OptionChainPatternOccurrence extends Model
{
    protected $fillable = [
        'instrument', 'trade_date', 'capture_id', 'captured_at', 'pattern_name', 'direction',
        'confidence', 'ret_30m', 'ret_close', 'mfe', 'mae', 'result',
    ];

    protected function casts(): array
    {
        return [
            'trade_date'  => 'date',
            'captured_at' => 'datetime',
            'confidence'  => 'integer',
            'ret_30m'     => 'decimal:2',
            'ret_close'   => 'decimal:2',
            'mfe'         => 'decimal:2',
            'mae'         => 'decimal:2',
        ];
    }

    /** @return BelongsTo<OptionChainCapture, $this> */
    public function capture(): BelongsTo
    {
        return $this->belongsTo(OptionChainCapture::class, 'capture_id');
    }
}
