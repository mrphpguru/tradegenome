<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;

/**
 * The cockpit header quote — the instrument's spot (last index/contract price), its
 * front-month future (the option-chain future reference), and the intraday change. A
 * lightweight, derive-on-read snapshot refreshed by the cockpit's quote poll.
 */
final readonly class CockpitQuote
{
    public function __construct(
        public string $symbol,
        public ?float $spot,
        public ?float $future,
        public ?float $change,      // spot vs the session open
        public ?float $pctChange,
        public ?CarbonImmutable $asOf,
        public ?string $futureExpiry = null,   // front-month contract expiry label, e.g. "30 Jun 2026"
    ) {}

    public static function empty(string $symbol): self
    {
        return new self($symbol, null, null, null, null, null, null);
    }
}
