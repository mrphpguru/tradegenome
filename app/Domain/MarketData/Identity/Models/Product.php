<?php

namespace App\Domain\MarketData\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A contract SERIES — the level at which exchanges actually publish specifications. CME publishes
 * specs for `ES` and lists `ESZ6`; NSE publishes NIFTY option specs and lists ~1,900 strikes. Tick
 * size, contract size, settlement, exercise style and expiry rule are identical across a family and
 * change per family, so keeping them here is what stops them being copied onto (and drifting across)
 * every instrument row.
 *
 * Classified as Reference Data, not Core Domain (final sign-off D4): no engine reasons ABOUT a
 * product — it reads specs THROUGH an instrument. Products are addressed directly only by
 * acquisition, screeners, and option-chain identity.
 *
 * See docs/api-work/MARKET_DOMAIN_MODEL.md §2.3.
 */
class Product extends Model
{
    protected $fillable = [
        'exchange_id', 'underlying_id', 'exchange_segment_id', 'code', 'name', 'kind',
        'quote_currency', 'tick_size', 'contract_size', 'settlement', 'exercise_style',
        'expiry_rule', 'settles_against_product_id', 'is_active', 'metadata_json',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'metadata_json' => 'array'];
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Exchange::class, 'exchange_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Underlying::class, 'underlying_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ExchangeSegment::class, 'exchange_segment_id');
    }

    public function instruments(): HasMany
    {
        return $this->hasMany(Instrument::class, 'product_id');
    }

    /** @return list<string> the declared capability set for this family */
    public function capabilities(): array
    {
        return DB::table('product_capabilities')
            ->where('product_id', $this->id)->pluck('capability')->all();
    }
}
