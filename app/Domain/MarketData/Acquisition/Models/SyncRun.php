<?php

namespace App\Domain\MarketData\Acquisition\Models;

use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An auditable record of one synchronization attempt — the platform's operational history.
 */
class SyncRun extends Model
{
    protected $fillable = [
        'instrument_id', 'timeframe', 'provider', 'kind', 'window_from', 'window_to',
        'rows_fetched', 'rows_inserted', 'rows_updated', 'duplicates', 'status', 'error',
        'started_at', 'finished_at', 'duration_ms',
    ];

    protected function casts(): array
    {
        return [
            'window_from' => 'datetime',
            'window_to' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'rows_fetched' => 'integer',
            'rows_inserted' => 'integer',
            'rows_updated' => 'integer',
            'duplicates' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
