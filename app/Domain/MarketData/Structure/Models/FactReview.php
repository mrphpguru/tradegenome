<?php

namespace App\Domain\MarketData\Structure\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A human validation verdict on a single fact (docs/smc-engine-clasic/37). Engine-agnostic — keyed on
 * the universal `fact_id`. The accumulation of these is the canonical validation dataset and the
 * regression suite for every future detector version.
 */
class FactReview extends Model
{
    public const VERDICTS = ['correct', 'incorrect', 'borderline'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
