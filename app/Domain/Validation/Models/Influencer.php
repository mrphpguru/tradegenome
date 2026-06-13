<?php

namespace App\Domain\Validation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An influencer whose calls/strategies are validated (Validation context). Global
 * reference data — no user_id. Profile facts only.
 */
class Influencer extends Model
{
    protected $fillable = [
        'handle', 'name', 'platform', 'channel_url', 'cadence_note', 'metadata_json',
    ];

    protected function casts(): array
    {
        return [
            'metadata_json' => 'array',
        ];
    }

    /** @return HasMany<InfluencerCall, $this> */
    public function calls(): HasMany
    {
        return $this->hasMany(InfluencerCall::class);
    }

    /** @return HasMany<StrategyDefinition, $this> */
    public function strategies(): HasMany
    {
        return $this->hasMany(StrategyDefinition::class);
    }
}
