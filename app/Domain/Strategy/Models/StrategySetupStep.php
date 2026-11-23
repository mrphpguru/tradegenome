<?php

namespace App\Domain\Strategy\Models;

use Illuminate\Database\Eloquent\Model;

/** One step of a live strategy setup (doc 96 W2b). Written only by SetupStepIngest; read-only everywhere else. */
class StrategySetupStep extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['payload' => 'array', 'is_ready' => 'boolean', 'candle_at' => 'datetime', 'recorded_at' => 'datetime'];
    }
}
