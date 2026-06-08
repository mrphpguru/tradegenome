<?php

namespace App\Domain\MarketData\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One tradable instrument in the broker-independent registry (MD-1). The canonical
 * join key for the market-data layer — candle/quote providers resolve a trade to a
 * row here, then use instrument_token internally. Nothing outside the MD layer
 * should read instrument_token directly.
 */
class InstrumentMaster extends Model
{
    protected $table = 'instrument_master';

    protected $fillable = [
        'source',
        'exchange',
        'instrument_token',
        'symbol',
        'name',
        'instrument_type',
        'expiry_date',
        'strike_price',
        'option_type',
        'lot_size',
        'tick_size',
        'is_active',
        'metadata_json',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date'   => 'date',
            'strike_price'  => 'decimal:4',
            'lot_size'      => 'integer',
            'tick_size'     => 'decimal:4',
            'is_active'     => 'boolean',
            'metadata_json' => 'array',
        ];
    }
}
