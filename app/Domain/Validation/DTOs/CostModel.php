<?php

namespace App\Domain\Validation\DTOs;

/**
 * The realistic trading-cost assumptions a CapitalSimulator charges per trade (Validation
 * context, Mode A). Defaults approximate an Indian NIFTY-futures-style discount-broker
 * profile; every field is overridable so a different instrument/broker drops in.
 *
 * - `brokeragePerOrder` — flat ₹ per order (a round trip = 2 orders).
 * - `exchangeFeeBps` — exchange + regulatory (SEBI, stamp) charges, on total turnover.
 * - `sttBps` — Securities Transaction Tax, charged on the SELL-side notional only.
 * - `slippageBps` — assumed adverse fill, per side, on turnover.
 *
 * 1 bp = 0.01% = 0.0001. GST on brokerage/exchange is deliberately NOT modelled (see risks).
 */
final readonly class CostModel
{
    public function __construct(
        public float $brokeragePerOrder = 20.0,
        public float $exchangeFeeBps = 0.5,
        public float $sttBps = 1.25,
        public float $slippageBps = 1.0,
    ) {}
}
