<?php

namespace App\Domain\Preparation\Models;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Preparation\Enums\MarketBias;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradePlan extends Model
{
    protected $table = 'trade_plans';

    protected $fillable = [
        'daily_preparation_id',
        'user_id',
        'strategy_version_id',
        'symbol',
        'market',
        'bias',
        'conviction',
        'support',
        'resistance',
        'prev_day_high',
        'prev_day_low',
        'weekly_high',
        'weekly_low',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'market'        => Market::class,
            'bias'          => MarketBias::class,
            'conviction'    => 'integer',
            'support'       => 'decimal:8',
            'resistance'    => 'decimal:8',
            'prev_day_high' => 'decimal:8',
            'prev_day_low'  => 'decimal:8',
            'weekly_high'   => 'decimal:8',
            'weekly_low'    => 'decimal:8',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function dailyPreparation(): BelongsTo
    {
        return $this->belongsTo(DailyPreparation::class);
    }

    public function strategyVersion(): BelongsTo
    {
        return $this->belongsTo(StrategyVersion::class);
    }

    public function scenarios(): HasMany
    {
        return $this->hasMany(TradePlanScenario::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Executions that were taken against this plan (plan-vs-outcome bridge). */
    public function executions(): HasMany
    {
        return $this->hasMany(StrategyExecution::class);
    }
}
