<?php

namespace App\Domain\Dataset\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One raw historical OHLCV bar (Dataset Explorer context, Phase 5). Market facts only —
 * no interpretation. Append-only / never purged; written solely by the candle ingest,
 * read via CandleReader. `contract_expiry` is '' for index spot / continuous series.
 */
class MarketCandle extends Model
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
