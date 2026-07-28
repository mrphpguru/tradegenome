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
        public readonly ?float $spotRef = null,   // MF-15 — cash/index spot; null for MCX (no spot exists)
        // Which provider actually supplied the spot — NOT necessarily `source`, because spot is a
        // provider-independent fact resolved through SpotReferenceResolver's own priority order.
        public readonly ?string $spotSource = null,
        // MF-17/MF-32 — the front future's circuit band + best-5 depth, wherever the provider
        // returns them (verified live on SmartAPI 2026-07-27; Kotak unverified, stays null until
        // a live discovery pass confirms its field names).
        public readonly ?float $futureLowerCircuit = null,
        public readonly ?float $futureUpperCircuit = null,
        /** @var array{buy: list<array{price: float, quantity: int, orders: int}>, sell: list<array{price: float, quantity: int, orders: int}>}|null */
        public readonly ?array $futureDepth = null,
    ) {}

    public function failed(): bool
    {
        return $this->status === 'failed';
    }
}
