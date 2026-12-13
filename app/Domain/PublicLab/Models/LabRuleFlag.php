<?php

namespace App\Domain\PublicLab\Models;

use App\Domain\PublicLab\Enums\LabFlagStatus;
use Illuminate\Database\Eloquent\Model;

class LabRuleFlag extends Model
{
    protected $fillable = ['strategy_key', 'version', 'step', 'source_says', 'video_time', 'credit_name', 'visitor', 'status', 'fixed_in_version', 'owner_note'];

    protected $hidden = ['visitor'];

    protected function casts(): array
    {
        return ['status' => LabFlagStatus::class];
    }
}
