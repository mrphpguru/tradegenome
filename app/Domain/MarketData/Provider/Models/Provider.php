<?php

namespace App\Domain\MarketData\Provider\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A market-data provider in the registry (smartapi, kotak, bhavcopy, …). For P1 this holds
 * identity + priority + health; capabilities/rate-limits are JSON until routing consumes
 * them at P4.
 */
class Provider extends Model
{
    protected $fillable = [
        'key', 'name', 'capabilities_json', 'priority', 'rate_limit_json', 'enabled', 'status', 'last_health_at',
    ];

    protected function casts(): array
    {
        return [
            'capabilities_json' => 'array',
            'rate_limit_json' => 'array',
            'enabled' => 'boolean',
            'last_health_at' => 'datetime',
        ];
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(ProviderInstrumentMap::class, 'provider', 'key');
    }
}
