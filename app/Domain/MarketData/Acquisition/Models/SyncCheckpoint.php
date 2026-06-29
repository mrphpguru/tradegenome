<?php

namespace App\Domain\MarketData\Acquisition\Models;

use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The persisted, authoritative synchronization progress for a sync unit. Progress is read from
 * here — never inferred from MAX(ts).
 */
class SyncCheckpoint extends Model
{
    protected $fillable = [
        'instrument_id', 'timeframe', 'provider', 'last_synced_ts', 'backfilled_from',
        'last_run_at', 'status', 'last_error',
    ];

    protected function casts(): array
    {
        return [
            'last_synced_ts' => 'datetime',
            'backfilled_from' => 'datetime',
            'last_run_at' => 'datetime',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
