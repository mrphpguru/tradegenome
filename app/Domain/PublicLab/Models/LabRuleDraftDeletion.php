<?php

namespace App\Domain\PublicLab\Models;

use Illuminate\Database\Eloquent\Model;

/** The one line kept when the owner deletes a rule draft: what it was, its last result, and when (doc 81 §6). */
class LabRuleDraftDeletion extends Model
{
    protected $fillable = ['draft_id', 'name', 'market', 'source_url', 'file_hash', 'ir_hash', 'result', 'paper_trades', 'real_trades',
        'strategy_version_id', 'deleted_by'];

    protected function casts(): array
    {
        return ['result' => 'array'];
    }
}
