<?php

namespace App\Domain\Preparation\Models;

use App\Domain\Preparation\Enums\ScenarioType;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradePlanScenario extends Model
{
    protected $table = 'trade_plan_scenarios';

    protected $fillable = [
        'trade_plan_id',
        'user_id',
        'type',
        'conditions',
        'entry',
        'stop',
        'target',
        'planned_quantity',
        'notes',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'type'             => ScenarioType::class,
            'entry'            => 'decimal:8',
            'stop'             => 'decimal:8',
            'target'           => 'decimal:8',
            'planned_quantity' => 'decimal:8',
            'sort_order'       => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tradePlan(): BelongsTo
    {
        return $this->belongsTo(TradePlan::class);
    }

    /**
     * Planned reward-to-risk, derived from entry/stop/target. Null when any
     * leg is missing or risk is zero. Truncated to 2 dp (bcmath ethos —
     * descriptive, never rounded up to flatter the plan).
     */
    public function riskReward(): ?string
    {
        if ($this->entry === null || $this->stop === null || $this->target === null) {
            return null;
        }

        $risk = abs((float) $this->entry - (float) $this->stop);
        $reward = abs((float) $this->target - (float) $this->entry);

        if ($risk <= 0.0) {
            return null;
        }

        return bcdiv((string) $reward, (string) $risk, 2);
    }
}
