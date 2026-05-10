<?php

namespace App\Domain\Strategy\Models;

use App\Domain\Execution\Models\StrategyExecution;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StrategyVersion extends Model
{
    protected $table = 'strategy_versions';

    protected $fillable = [
        'strategy_id',
        'version_number',
        'entry_rules',
        'exit_rules',
        'risk_rules',
        'timeframe',
        'markets',
        'notes',
        'is_active',
        'effective_from',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'markets'        => 'array',
            'is_active'      => 'boolean',
            'effective_from' => 'datetime',
        ];
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(Strategy::class);
    }

    public function executions(): HasMany
    {
        return $this->hasMany(StrategyExecution::class);
    }
}
