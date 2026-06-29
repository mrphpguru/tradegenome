<?php

namespace App\Domain\MarketData\Acquisition\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A point-in-time provider health snapshot, derived from recent sync_runs.
 */
class ProviderHealthCheck extends Model
{
    protected $fillable = [
        'provider', 'status', 'healthy', 'error_rate', 'avg_latency_ms', 'recent_runs',
        'rate_limited', 'last_ok_at', 'detail', 'checked_at',
    ];

    protected function casts(): array
    {
        return [
            'healthy' => 'boolean',
            'error_rate' => 'decimal:2',
            'avg_latency_ms' => 'integer',
            'recent_runs' => 'integer',
            'rate_limited' => 'boolean',
            'last_ok_at' => 'datetime',
            'checked_at' => 'datetime',
        ];
    }
}
