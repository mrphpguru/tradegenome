<?php

namespace App\Domain\Strategy\Models;

use App\Domain\Execution\Models\StrategyExecution;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Strategy extends Model
{
    protected $table = 'strategies';

    protected $fillable = [
        'user_id',
        'name',
        'description',
        'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(StrategyVersion::class)->orderBy('version_number');
    }

    public function activeVersion(): HasMany
    {
        return $this->hasMany(StrategyVersion::class)->where('is_active', true);
    }

    public function executions(): HasManyThrough
    {
        return $this->hasManyThrough(
            StrategyExecution::class,
            StrategyVersion::class,
            'strategy_id',          // FK on strategy_versions
            'strategy_version_id',  // FK on strategy_executions
        );
    }
}
