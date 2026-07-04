<?php

namespace App\Domain\Validation\Library\Models;

use App\Domain\Validation\Models\StrategyDefinition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A computed reference backtest for a house library entry (docs/strategy-lab/strategy-factory/
 * 04 §3, ADR-004). Produced by `library:reference-backtest` running the real engine over the real
 * warehouse. The only place the Library stores performance numbers — always rendered with its
 * provenance, never authored.
 */
class ReferenceBacktest extends Model
{
    protected $fillable = [
        'strategy_definition_id', 'instrument', 'granularity', 'window_from', 'window_to',
        'candles_count', 'trades', 'metrics', 'engine_version', 'band_config_version', 'computed_at',
    ];

    protected function casts(): array
    {
        return [
            'metrics' => 'array',
            'window_from' => 'immutable_date',
            'window_to' => 'immutable_date',
            'candles_count' => 'integer',
            'trades' => 'integer',
            'computed_at' => 'immutable_datetime',
        ];
    }

    /** Verified = the reference run cleared the minimum-trade gate (docs/…/08 Verification). */
    public function isVerified(int $minTrades): bool
    {
        return $this->trades >= $minTrades;
    }

    public function metric(string $key): ?float
    {
        $value = $this->metrics[$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    /** @return BelongsTo<StrategyDefinition, $this> */
    public function strategy(): BelongsTo
    {
        return $this->belongsTo(StrategyDefinition::class, 'strategy_definition_id');
    }
}
