<?php

namespace App\Domain\WorkflowEvents\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkflowEvent extends Model
{
    protected $table = 'workflow_events';

    protected $fillable = [
        'user_id',
        'event_type',
        'subject_type',
        'subject_id',
        'context',
        'session_hash',
        'happened_at',
    ];

    protected function casts(): array
    {
        return [
            'context'     => 'array',
            'happened_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
