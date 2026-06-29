<?php

namespace App\Domain\MarketData\Acquisition\Models;

use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One acquisition sync unit: collect this instrument's `timeframe` from `provider`. The
 * config that makes onboarding instruments a data change, not a code change.
 */
class WatchSetEntry extends Model
{
    protected $table = 'watch_set';

    protected $fillable = [
        'instrument_id', 'provider', 'timeframe', 'history_years', 'sync_frequency',
        'overlap_days', 'priority', 'is_active', 'metadata_json',
    ];

    protected function casts(): array
    {
        return [
            'history_years' => 'integer',
            'overlap_days' => 'integer',
            'priority' => 'integer',
            'is_active' => 'boolean',
            'metadata_json' => 'array',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
