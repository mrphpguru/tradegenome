<?php

namespace App\Domain\Forex\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One raw historical OHLCV bar for a global forex/spot pair (Forex context). Deliberately mirrors
 * {@see \App\Domain\Dataset\Models\MarketCandle} column-for-column so the same readers work here —
 * only the table differs. Market facts only; append-only, written solely by the forex candle sync.
 * `contract_expiry` is '' (spot); `oi` is null (forex has no open interest).
 */
class ForexCandle extends Model
{
    protected $fillable = [
        'instrument', 'instrument_id', 'source_instrument_id', 'segment', 'source', 'granularity', 'contract_expiry',
        'ts', 'open', 'high', 'low', 'close', 'volume', 'oi',
    ];

    protected function casts(): array
    {
        return [
            'ts'     => 'datetime',
            'instrument_id'        => 'integer',
            'source_instrument_id' => 'integer',
            'open'   => 'decimal:4',
            'high'   => 'decimal:4',
            'low'    => 'decimal:4',
            'close'  => 'decimal:4',
            'volume' => 'integer',
            'oi'     => 'integer',
        ];
    }
}
