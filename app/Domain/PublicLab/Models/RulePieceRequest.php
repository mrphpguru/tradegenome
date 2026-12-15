<?php

namespace App\Domain\PublicLab\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A rule the strategy builder has no piece for yet, asked for by the owner ("Ask for this piece"). */
class RulePieceRequest extends Model
{
    protected $fillable = ['lab_rule_draft_id', 'text', 'video_at', 'status', 'block', 'asked_by'];

    public function draft(): BelongsTo
    {
        return $this->belongsTo(LabRuleDraft::class, 'lab_rule_draft_id');
    }
}
