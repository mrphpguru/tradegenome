<?php

namespace App\Domain\MarketData\Acquisition\Models;

use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A detected missing trading session for a sync unit — the platform's persistent record of
 * "data that should exist but doesn't", and its repair lifecycle.
 */
class DataGap extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_REPAIRING = 'repairing';
    public const STATUS_FILLED = 'filled';
    public const STATUS_UNFILLABLE = 'unfillable';

    protected $fillable = [
        'instrument_id', 'timeframe', 'provider', 'gap_date', 'reason', 'status',
        'expected_bars', 'actual_bars', 'attempts', 'last_error', 'detected_at', 'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'gap_date' => 'date',
            'expected_bars' => 'integer',
            'actual_bars' => 'integer',
            'attempts' => 'integer',
            'detected_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
