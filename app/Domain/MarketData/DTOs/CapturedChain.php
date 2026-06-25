<?php

namespace App\Domain\MarketData\DTOs;

/**
 * One provider's option-chain snapshot for an underlying, ready to persist (MSC-0 Layer A).
 * Provider-agnostic: `rows` are already folded one-per-strike with the canonical
 * ce/pe oi/ltp/volume columns, so every provider lands the same shape in option_chain_strikes.
 */
final class CapturedChain
{
    /**
     * @param  list<array<string, mixed>>  $rows  folded strike rows (strike, ce_oi, ce_ltp, …)
     */
    public function __construct(
        public readonly string $underlying,
        public readonly string $segment,
        public readonly string $expiry,
        public readonly ?float $futureRef,
        public readonly ?int $futureOi,
        public readonly ?float $atm,
        public readonly array $rows,
        public readonly int $quotedLegs,
        public readonly string $status,   // ok | partial | failed
    ) {}

    public function failed(): bool
    {
        return $this->status === 'failed';
    }
}
