<?php

namespace App\Domain\MarketData\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable opening reference for one instrument on one trade date (MD-3). All OI
 * migration is measured against this. Created once via firstOrCreate; never updated.
 */
class OptionChainDailyBaseline extends Model
{
    protected $fillable = [
        'instrument', 'trade_date', 'capture_id',
        'opening_spot', 'opening_atm', 'opening_pcr', 'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'trade_date'   => 'date',
            'captured_at'  => 'datetime',
            'opening_spot' => 'decimal:4',
            'opening_atm'  => 'decimal:4',
            'opening_pcr'  => 'decimal:2',
        ];
    }

    /** @return BelongsTo<OptionChainCapture, $this> */
    public function capture(): BelongsTo
    {
        return $this->belongsTo(OptionChainCapture::class, 'capture_id');
    }
}
