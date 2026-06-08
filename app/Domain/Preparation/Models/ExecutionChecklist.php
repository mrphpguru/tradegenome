<?php

namespace App\Domain\Preparation\Models;

use App\Domain\Execution\Models\StrategyExecution;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExecutionChecklist extends Model
{
    protected $table = 'execution_checklists';

    /** The fixed pre-trade checklist items → human labels. */
    public const ITEMS = [
        'bias_confirmed'       => 'Bias confirmed',
        'trend_confirmed'      => 'Trend confirmed',
        'liquidity_identified' => 'Liquidity identified',
        'risk_calculated'      => 'Risk calculated',
        'position_size_valid'  => 'Position size valid',
    ];

    protected $fillable = [
        'strategy_execution_id',
        'user_id',
        'bias_confirmed',
        'trend_confirmed',
        'liquidity_identified',
        'risk_calculated',
        'position_size_valid',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'bias_confirmed'       => 'boolean',
            'trend_confirmed'      => 'boolean',
            'liquidity_identified' => 'boolean',
            'risk_calculated'      => 'boolean',
            'position_size_valid'  => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(StrategyExecution::class, 'strategy_execution_id');
    }

    public function checkedCount(): int
    {
        return count(array_filter(array_keys(self::ITEMS), fn (string $key) => (bool) $this->{$key}));
    }

    /**
     * Readiness as the share of checklist items confirmed. Truncated, never
     * rounded up — a 3-of-5 checklist is 60, not a flattering bump.
     */
    public function readiness(): int
    {
        return (int) floor($this->checkedCount() * 100 / count(self::ITEMS));
    }
}
