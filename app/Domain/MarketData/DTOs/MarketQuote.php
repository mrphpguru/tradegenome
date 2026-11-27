<?php

namespace App\Domain\MarketData\DTOs;

/**
 * A live/last-traded quote for one instrument, source-agnostic. Numbers are floats
 * (display values, not money math) — this is real-time market state, not an
 * execution outcome. `instrumentId` ties it back to the instrument master row.
 */
final readonly class MarketQuote
{
    public function __construct(
        public ?int $instrumentId,
        public string $symbol,
        public string $exchange,
        public string $token,
        public float $ltp,
        public float $change,
        public float $pctChange,
        public float $open,
        public float $high,
        public float $low,
        public float $close,
        public float $volume,
        public float $oi,
        public ?string $updatedAt,
        // MF-17/MF-32 — best-5 depth + circuit band. Null wherever a provider doesn't return it
        // (Kotak's fields are unverified, per docs/audit/2026-07-27-market-data-warehouse-audit.md);
        // never required, so a provider without them degrades cleanly instead of throwing.
        public ?float $lowerCircuit = null,
        public ?float $upperCircuit = null,
        /** @var array{buy: list<array{price: float, quantity: int, orders: int}>, sell: list<array{price: float, quantity: int, orders: int}>}|null */
        public ?array $depth = null,
        // Best bid / ask where a provider sends them without a book (Fyers' quote); a book, when present, wins.
        public ?float $bid = null,
        public ?float $ask = null,
    ) {}
}
