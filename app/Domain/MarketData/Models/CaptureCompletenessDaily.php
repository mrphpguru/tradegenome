<?php

namespace App\Domain\MarketData\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Persisted daily capture-completeness rollup (MSC-0 Workstream 1). Idempotently
 * upserted per (trade_date, underlying) by `capture:completeness`. Trend evidence for
 * the Gate-0 continuity soak; not on the read path.
 */
class CaptureCompletenessDaily extends Model
{
    protected $table = 'capture_completeness_daily';

    protected $fillable = [
        'trade_date', 'underlying', 'session',
        'expected_slots', 'actual_slots', 'score',
        'status_ok', 'status_partial', 'status_failed',
        'leg_count_min', 'baseline_present', 'healthy',
    ];

    protected function casts(): array
    {
        return [
            'trade_date' => 'date',
            'score' => 'decimal:4',
            'baseline_present' => 'boolean',
            'healthy' => 'boolean',
        ];
    }
}
