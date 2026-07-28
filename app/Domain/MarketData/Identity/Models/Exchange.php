<?php

namespace App\Domain\MarketData\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An exchange (NSE, BSE, MCX, COMEX, …). Identity plane — provider-independent.
 */
class Exchange extends Model
{
    public const MARKET_GROUP_INDIAN = 'INDIAN';

    public const MARKET_GROUP_GLOBAL = 'GLOBAL';

    protected $fillable = ['code', 'market_group', 'name', 'country', 'timezone', 'currency', 'is_active', 'metadata_json'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'metadata_json' => 'array'];
    }

    public function segments(): HasMany
    {
        return $this->hasMany(ExchangeSegment::class);
    }
}
