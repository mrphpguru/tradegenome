<?php

namespace App\Domain\MarketData\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The abstract market a trader thinks in (NIFTY, CRUDEOIL, GOLD). Groups its concrete
 * instruments — index-spot, dated futures contracts, options, the continuous series.
 */
class Underlying extends Model
{
    protected $fillable = ['exchange_segment_id', 'symbol', 'name', 'asset_class', 'is_active', 'metadata_json'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'metadata_json' => 'array'];
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(ExchangeSegment::class, 'exchange_segment_id');
    }

    public function instruments(): HasMany
    {
        return $this->hasMany(Instrument::class);
    }
}
