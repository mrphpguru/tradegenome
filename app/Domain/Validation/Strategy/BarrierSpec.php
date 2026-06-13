<?php

namespace App\Domain\Validation\Strategy;

use InvalidArgumentException;

/**
 * A price-distance barrier for a stop or target exit (Validation context, Mode A). The
 * distance is expressed in exactly one basis: absolute `points`, a `pct` of the entry price,
 * or a multiple of an `atr` indicator series. Pure data; the StrategyEvaluator resolves it to
 * a price level at the entry bar.
 */
final readonly class BarrierSpec
{
    public function __construct(
        public ?float $points = null,
        public ?float $pct = null,
        public ?string $atrRef = null,
        public float $atrMult = 1.0,
    ) {}

    /**
     * Absolute price distance from entry. `$atrValue` is the ATR series value at the entry
     * bar (null during warmup). Returns null when the basis can't be resolved (ATR not yet
     * valid) — the caller treats the barrier as inactive for that trade.
     */
    public function distance(float $entryPrice, ?float $atrValue): ?float
    {
        if ($this->points !== null) {
            return abs($this->points);
        }
        if ($this->pct !== null) {
            return abs($entryPrice * $this->pct / 100);
        }
        if ($this->atrRef !== null) {
            return $atrValue === null ? null : abs($atrValue * $this->atrMult);
        }

        throw new InvalidArgumentException('Barrier has no points/pct/atr basis.');
    }
}
