<?php

namespace App\Domain\Validation\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A resumable research-study draft (Phase 2 wizard). Holds the full pre-registration in
 * progress — identity/claim, market scope, thesis, and the rules in the wizard's friendly
 * shape — before it is locked into a StrategyDefinition + StrategyThesis. `user_id`-scoped.
 */
class StrategyDraft extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'regime_works' => 'array',
            'regime_avoid' => 'array',
            'failure_criteria' => 'array',
            'capital_plan' => 'array',
            'expectations' => 'array',
            'rules' => 'array',
            'position_plan' => 'array',
            'confidence' => 'integer',
            'current_step' => 'integer',
            'claim_win_min' => 'integer',
            'claim_win_max' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
