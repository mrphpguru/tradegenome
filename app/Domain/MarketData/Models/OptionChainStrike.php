<?php

namespace App\Domain\MarketData\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Raw CE/PE OI, LTP and volume at one strike within an OptionChainCapture (MD-2).
 */
class OptionChainStrike extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'capture_id', 'strike',
        'ce_oi', 'ce_ltp', 'ce_volume',
        'pe_oi', 'pe_ltp', 'pe_volume',
        'ce_bid', 'ce_ask', 'ce_bid_qty', 'ce_ask_qty',
        'pe_bid', 'pe_ask', 'pe_bid_qty', 'pe_ask_qty',
    ];

    protected function casts(): array
    {
        return [
            'strike'    => 'decimal:4',
            'ce_oi'     => 'integer',
            'ce_ltp'    => 'decimal:4',
            'ce_volume' => 'integer',
            'pe_oi'     => 'integer',
            'pe_ltp'    => 'decimal:4',
            'pe_volume' => 'integer',
            // Nullable throughout: these stay null wherever the provider reported no depth, and
            // casting must not turn that absence into 0.0.
            'ce_bid' => 'decimal:4', 'ce_ask' => 'decimal:4',
            'pe_bid' => 'decimal:4', 'pe_ask' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<OptionChainCapture, $this> */
    public function capture(): BelongsTo
    {
        return $this->belongsTo(OptionChainCapture::class, 'capture_id');
    }
}
