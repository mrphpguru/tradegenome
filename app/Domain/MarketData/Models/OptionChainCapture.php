<?php

namespace App\Domain\MarketData\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One option-chain snapshot for an underlying + expiry at a moment in time (MD-2).
 * Global reference data — no user_id. Raw facts only; PCR/ΔOI/max-pain derive on read.
 */
class OptionChainCapture extends Model
{
    protected $fillable = [
        'underlying', 'exchange', 'expiry_date', 'captured_at',
        'future_ref', 'future_oi', 'atm_strike', 'leg_count', 'status', 'source',
    ];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'captured_at' => 'datetime',
            'future_ref'  => 'decimal:4',
            'future_oi'   => 'integer',
            'atm_strike'  => 'decimal:4',
            'leg_count'   => 'integer',
        ];
    }

    /** @return HasMany<OptionChainStrike, $this> */
    public function strikes(): HasMany
    {
        return $this->hasMany(OptionChainStrike::class, 'capture_id');
    }
}
