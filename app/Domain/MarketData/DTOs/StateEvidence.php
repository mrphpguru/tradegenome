<?php

namespace App\Domain\MarketData\DTOs;

/**
 * MSE-1A · one factual, descriptive evidence line behind a state reading. Labels
 * state measurements ("Net move 1.9× ATR over 20 bars") — never advice or causal
 * claims. The vocabulary guard covers these strings.
 */
final readonly class StateEvidence
{
    public function __construct(
        public string $label,
        public float $weight,   // 0..1 contribution to the reading's fit
    ) {}
}
