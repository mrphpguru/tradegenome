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
        ];
    }

    /** @return BelongsTo<OptionChainCapture, $this> */
    public function capture(): BelongsTo
    {
        return $this->belongsTo(OptionChainCapture::class, 'capture_id');
    }
}
