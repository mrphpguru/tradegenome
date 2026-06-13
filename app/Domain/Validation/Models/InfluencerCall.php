<?php

namespace App\Domain\Validation\Models;

use App\Domain\Validation\Enums\CallType;
use App\Domain\Validation\Enums\Direction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One manually-entered influencer call (Validation context, Mode B). **Raw facts only** —
 * the model stores what was said and where (`source_url`), never any computed outcome,
 * score, regime, or excursion. Scoring is a separate, later concern.
 */
class InfluencerCall extends Model
{
    protected $fillable = [
        'influencer_id', 'instrument', 'direction', 'entry_zone', 'target', 'stop',
        'timeframe', 'called_at', 'source_url', 'call_type', 'confidence_note', 'metadata_json',
    ];

    protected function casts(): array
    {
        return [
            'direction'     => Direction::class,
            'call_type'     => CallType::class,
            'called_at'     => 'datetime',
            'entry_zone'    => 'decimal:4',
            'target'        => 'decimal:4',
            'stop'          => 'decimal:4',
            'metadata_json' => 'array',
        ];
    }

    /** @return BelongsTo<Influencer, $this> */
    public function influencer(): BelongsTo
    {
        return $this->belongsTo(Influencer::class);
    }
}
