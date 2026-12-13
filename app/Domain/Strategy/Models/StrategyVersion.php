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
        'ir',
        'ir_hash',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'markets'        => 'array',
            'is_active'      => 'boolean',
            'effective_from' => 'datetime',
            'ir'             => 'array',
        ];
    }

    /** A stored rule (SB-3) is never changed: a new rule is a new version, so its sealed test months stay one-shot. */
    protected static function booted(): void
    {
        static::updating(function (self $v) {
            if ($v->getOriginal('ir_hash') !== null && ($v->isDirty('ir') || $v->isDirty('ir_hash'))) {
                throw new \LogicException('A stored rule (ir) is never changed; publish a new version.');
            }
        });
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
