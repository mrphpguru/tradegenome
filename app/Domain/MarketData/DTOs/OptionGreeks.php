<?php

namespace App\Domain\MarketData\DTOs;

/**
 * Implied vol + greeks for a single option leg, in display units: iv as a decimal
 * (0.18 = 18%), vega per 1% vol, theta per calendar day, rho per 1% rate. Derived on read
 * from a captured leg — never stored, so a re-tuned rate or model re-derives cleanly.
 * Null is a first-class value: an unsolvable / illiquid leg yields no fabricated greeks.
 */
final readonly class OptionGreeks
{
    public function __construct(
        public float $iv,
        public float $delta,
        public float $gamma,
        public float $vega,
        public float $theta,
        public float $rho,
        public float $theoPrice,
    ) {}
}
