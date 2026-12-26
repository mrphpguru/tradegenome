<?php

namespace App\Domain\PublicLab\Models;

use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\Strategy\Models\StrategyVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An AI draft of a requested strategy as rule blocks (SB-3), waiting for the owner's decision. */
class LabRuleDraft extends Model
{
    protected $fillable = ['request_id', 'source_url', 'model', 'file_hash', 'summary', 'family', 'raw', 'transcript', 'examples', 'ir', 'readings', 'verdict', 'choices', 'marks',
        'not_fitting', 'errors', 'status', 'decided_by', 'decided_at', 'note', 'strategy_version_id', 'archived_at', 'parent_id'];

    protected function casts(): array
    {
        return [
            'request_id' => 'integer',
            'ir' => 'array',
            'readings' => 'array',
            'verdict' => 'array',
            'transcript' => 'array',
            'examples' => 'array',
            'choices' => 'array',
            'marks' => 'array',
            'not_fitting' => 'array',
            'errors' => 'array',
            'status' => LabDraftStatus::class,
            'decided_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
        ];
    }

    /** The draft this one was changed from in the builder (mockup 128). */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(StrategyVersion::class, 'strategy_version_id');
    }
}
