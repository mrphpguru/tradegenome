<?php

namespace App\Domain\MarketData\Provider\Models;

use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The one place broker tokens live: instruments.id ⇄ (provider, provider_token). Adapters
 * translate here and nowhere else, keeping the rest of the platform provider-independent.
 */
class ProviderInstrumentMap extends Model
{
    protected $table = 'provider_instrument_map';

    protected $fillable = [
        'instrument_id', 'parent_tg_id', 'provider', 'provider_token', 'provider_symbol',
        'provider_segment', 'raw_meta_json', 'is_active', 'last_verified_at',
    ];

    protected function casts(): array
    {
        return ['raw_meta_json' => 'array', 'is_active' => 'boolean', 'last_verified_at' => 'datetime'];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    /** Family TG identity this broker token belongs under (null when instrument_id is the TG itself). */
    public function parentTg(): BelongsTo
    {
        return $this->belongsTo(Instrument::class, 'parent_tg_id');
    }
}
