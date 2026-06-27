<?php

namespace App\Domain\Validation\Models;

use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A codified strategy (Validation context, Mode A). `ruleset` is JSON data only — this
 * model holds no evaluation logic. `influencer_id` null = user/house-authored;
 * `created_by` null = global/system.
 */
class StrategyDefinition extends Model
{
    protected $fillable = [
        'influencer_id', 'created_by', 'name', 'instrument_scope', 'timeframe',
        'style', 'ruleset', 'process_json', 'position_plan', 'source_url', 'status', 'metadata_json',
    ];

    protected function casts(): array
    {
        return [
            'instrument_scope' => 'array',
            'ruleset'          => 'array',
            'process_json'     => 'array',
            'position_plan'    => 'array',
            'metadata_json'    => 'array',
            'style'            => Style::class,
            'status'           => StrategyStatus::class,
        ];
    }

    /** @return BelongsTo<Influencer, $this> */
    public function influencer(): BelongsTo
    {
        return $this->belongsTo(Influencer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The pre-registered, immutable-after-lock Strategy Thesis (Pillar 3 spine). */
    public function thesis(): HasOne
    {
        return $this->hasOne(StrategyThesis::class);
    }
}
