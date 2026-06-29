<?php

namespace App\Domain\MarketData\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A tradeable segment within an exchange (NSE_CM, NSE_FO, MCX_FUT, …). Carries the default
 * session window that the trading calendar and gap detection hang off.
 */
class ExchangeSegment extends Model
{
    protected $fillable = [
        'exchange_id', 'code', 'name', 'kind', 'session_open', 'session_close', 'is_active', 'metadata_json',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'metadata_json' => 'array'];
    }

    public function exchange(): BelongsTo
    {
        return $this->belongsTo(Exchange::class);
    }

    public function instruments(): HasMany
    {
        return $this->hasMany(Instrument::class);
    }
}
