<?php

namespace App\Domain\Evidence\Models;

use App\Domain\Evidence\Enums\EvidenceCategory;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class ExecutionEvidence extends Model
{
    protected $table = 'execution_evidence';

    protected $fillable = [
        'user_id',
        'strategy_execution_id',
        'trade_leg_id',
        'category',
        'disk',
        'path',
        'original_name',
        'mime_type',
        'size_bytes',
        'caption',
        'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'category'    => EvidenceCategory::class,
            'size_bytes'  => 'integer',
            'captured_at' => 'datetime',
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

    public function tradeLeg(): BelongsTo
    {
        return $this->belongsTo(TradeLeg::class, 'trade_leg_id');
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime_type, 'image/');
    }

    public function exists(): bool
    {
        return Storage::disk($this->disk)->exists($this->path);
    }
}
