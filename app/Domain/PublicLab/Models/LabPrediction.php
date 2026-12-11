<?php

namespace App\Domain\PublicLab\Models;

use Illuminate\Database\Eloquent\Model;

class LabPrediction extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['strategy_key', 'visitor', 'holds_up', 'win_band'];

    protected $hidden = ['visitor'];

    protected function casts(): array
    {
        return ['holds_up' => 'boolean'];
    }
}
