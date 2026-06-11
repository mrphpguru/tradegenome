<?php

namespace App\Domain\MarketData\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stored commentary for one instrument + capture (MD-3 Phase 2) — the substrate for
 * "what was the read at 10:30 vs what happened by close" replay/validation.
 */
class OptionChainCommentarySnapshot extends Model
{
    protected $fillable = [
        'instrument', 'trade_date', 'capture_id',
        'headline', 'summary', 'confidence', 'bull_score', 'bear_score',
    ];

    protected function casts(): array
    {
        return [
            'trade_date'  => 'date',
            'confidence'  => 'integer',
            'bull_score'  => 'integer',
            'bear_score'  => 'integer',
        ];
    }

    /** @return BelongsTo<OptionChainCapture, $this> */
    public function capture(): BelongsTo
    {
        return $this->belongsTo(OptionChainCapture::class, 'capture_id');
    }
}
