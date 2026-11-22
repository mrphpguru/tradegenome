<?php

namespace App\Domain\MarketData\Identity\Models;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Provider\Models\ProviderInstrumentMap;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The canonical, broker-independent instrument — the universal join key for the whole
 * platform. A "Contract" is an Instrument with kind ∈ {future, option}. A continuous future
 * (kind=continuous_future) is first-class; its candles are derived from dated contracts.
 *
 * `canonical_key` is the deterministic natural key from CanonicalKeyBuilder
 * (e.g. "NSE:NIFTY:INDEX", "MCX:CRUDEOIL:CONT", "NSE:NIFTY:FUT:20260825").
 * Numeric `id` is the database FK identity.
 */
class Instrument extends Model
{
    public const KIND_INDEX = 'index';
    public const KIND_SPOT = 'spot';
    public const KIND_EQUITY = 'equity';
    public const KIND_FUTURE = 'future';
    public const KIND_OPTION = 'option';
    public const KIND_CONTINUOUS_FUTURE = 'continuous_future';
    /** A future with no expiry (crypto venues' perpetual swaps): its bars are stored on itself, like spot. */
    public const KIND_PERPETUAL = 'perpetual';

    protected $fillable = [
        'underlying_id', 'product_id', 'exchange_segment_id', 'kind', 'symbol', 'canonical_key',
        'display_name', 'expiry_date', 'strike', 'option_type', 'settles_against_instrument_id',
        'lot_size', 'tick_size', 'roll_rule', 'adjustment',
        'first_seen', 'last_seen', 'is_active', 'metadata_json',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'first_seen' => 'date',
            'last_seen' => 'date',
            'strike' => 'decimal:4',
            'tick_size' => 'decimal:4',
            'is_active' => 'boolean',
            'metadata_json' => 'array',
        ];
    }

    /** A dated derivative (future/option) — the "Contract" subtype. */
    public function isContract(): bool
    {
        return in_array($this->kind, [self::KIND_FUTURE, self::KIND_OPTION], true);
    }

    public function underlying(): BelongsTo
    {
        return $this->belongsTo(Underlying::class);
    }

    /**
     * The contract series this instrument belongs to. Specs (tick, lot, settlement, expiry rule,
     * session schedule) are read THROUGH here rather than duplicated per contract — Product is
     * Reference Data, so no consumer navigates to it as a subject.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(ExchangeSegment::class, 'exchange_segment_id');
    }

    /** Family / settlement parent — TG identity for index/equity; dated future for commodity options. */
    public function settlesAgainst(): BelongsTo
    {
        return $this->belongsTo(self::class, 'settles_against_instrument_id');
    }

    /** Derived contracts that point at this instrument as parent. */
    public function settledContracts(): HasMany
    {
        return $this->hasMany(self::class, 'settles_against_instrument_id');
    }

    public function providerMappings(): HasMany
    {
        return $this->hasMany(ProviderInstrumentMap::class);
    }

    public function candles(): HasMany
    {
        return $this->hasMany(MarketCandle::class, 'instrument_id');
    }
}
