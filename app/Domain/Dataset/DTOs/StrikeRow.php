<?php

namespace App\Domain\Dataset\DTOs;

/**
 * One strike's observed state within a ChainSnapshot.
 *
 * Everything the warehouse actually stores per strike, and nothing it does not: there is no IV and
 * there are no greeks here, because those are DERIVED and this is a record of observation.
 *
 * Executable prices are nullable and stay null when the provider reported no book — a null bid and
 * a zero bid are different facts, and a spread computed from a fabricated zero is how a backtest
 * concludes a far wing was free.
 *
 * The canonical option identity is carried alongside, so a leg can be referenced by instrument_id
 * rather than by matching on (underlying, expiry, strike, side) strings.
 */
final readonly class StrikeRow
{
    public function __construct(
        public float $strike,
        public ?float $ceOi = null,
        public ?float $peOi = null,
        public ?float $ceLtp = null,
        public ?float $peLtp = null,
        public ?float $ceVolume = null,
        public ?float $peVolume = null,
        public ?float $ceBid = null,
        public ?float $ceAsk = null,
        public ?int $ceBidQty = null,
        public ?int $ceAskQty = null,
        public ?float $peBid = null,
        public ?float $peAsk = null,
        public ?int $peBidQty = null,
        public ?int $peAskQty = null,
        public ?int $ceInstrumentId = null,
        public ?int $peInstrumentId = null,
    ) {}

    /** Mid price for one side, or null when either leg of the book is unobserved. */
    public function mid(string $side): ?float
    {
        [$bid, $ask] = strtoupper($side) === 'CE' ? [$this->ceBid, $this->ceAsk] : [$this->peBid, $this->peAsk];

        return $bid === null || $ask === null ? null : ($bid + $ask) / 2;
    }
}
