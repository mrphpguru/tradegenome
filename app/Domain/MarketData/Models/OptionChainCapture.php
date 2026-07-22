<?php

namespace App\Domain\MarketData\Models;

use App\Domain\MarketData\Services\ChainCaptureProviderRegistry;
use Illuminate\Database\Eloquent\Builder;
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
            'future_ref' => 'decimal:4',
            'future_oi' => 'integer',
            'atm_strike' => 'decimal:4',
            'leg_count' => 'integer',
        ];
    }

    /** @return HasMany<OptionChainStrike, $this> */
    public function strikes(): HasMany
    {
        return $this->hasMany(OptionChainStrike::class, 'capture_id');
    }

    /**
     * Rows captured by one of OUR chain-capture providers, whichever they currently are.
     *
     * The valid `source` set is resolved from ChainCaptureProviderRegistry — the providers'
     * own source() strings — never a hardcoded list. This is the single place that rule lives:
     * a reader that hardcodes where('source','kotak') silently hides an instrument the moment it
     * moves provider (as happened when Stage 1 shifted MCX to SmartAPI). Adding a provider
     * (Fyers, Dhan) makes its rows visible through every ->captureSourced() call automatically.
     */
    public function scopeCaptureSourced(Builder $query): Builder
    {
        return $query->whereIn('source', app(ChainCaptureProviderRegistry::class)->sources());
    }
}
