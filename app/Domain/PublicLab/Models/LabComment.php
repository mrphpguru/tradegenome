<?php

namespace App\Domain\PublicLab\Models;

use App\Domain\PublicLab\Enums\LabCommentStatus;
use Illuminate\Database\Eloquent\Model;

class LabComment extends Model
{
    public const HIDE_AFTER_REPORTS = 3;

    protected $fillable = ['strategy_key', 'entry_ms', 'visitor', 'name', 'body', 'status', 'helpful', 'reports'];

    protected $hidden = ['visitor'];

    protected function casts(): array
    {
        return ['status' => LabCommentStatus::class, 'entry_ms' => 'integer', 'helpful' => 'integer', 'reports' => 'integer'];
    }
}
