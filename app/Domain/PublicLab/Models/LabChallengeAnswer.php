<?php

namespace App\Domain\PublicLab\Models;

use App\Domain\PublicLab\Enums\ChallengeChoice;
use Illuminate\Database\Eloquent\Model;

class LabChallengeAnswer extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['replay_key', 'visitor', 'choice'];

    protected $hidden = ['visitor'];

    protected function casts(): array
    {
        return ['choice' => ChallengeChoice::class];
    }
}
