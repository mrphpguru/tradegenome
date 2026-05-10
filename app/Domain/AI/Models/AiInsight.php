<?php

namespace App\Domain\AI\Models;

use App\Domain\Execution\Models\StrategyExecution;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiInsight extends Model
{
    protected $table = 'ai_insights';

    protected $fillable = [
        'strategy_execution_id',
        'analysis_type',
        'model',
        'prompt_version',
        'response',
        'confidence',
        'cost_usd',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'response'     => 'array',
            'confidence'   => 'decimal:2',
            'cost_usd'     => 'decimal:4',
            'generated_at' => 'datetime',
        ];
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(StrategyExecution::class, 'strategy_execution_id');
    }
}
