<?php

namespace App\Domain\MarketData\Structure\DTOs;

/**
 * PD-1 · TG-PS-002 · Bias — the higher-timeframe direction agreement (d1/h4/h1), presented as ONE
 * statement rather than three independent trend rows (PD-1 §8.2). It is an ANNOTATION on Price
 * Position ("bias favors the Demand side"), never a gate on whether a zone shows — Price Position
 * answers unconditionally regardless of bias (§2 Governing Principle).
 */
final readonly class BiasRead
{
    public function __construct(
        public string $label,     // 'Bullish' | 'Bearish' | 'Mixed'
        public ?string $detail,   // '2 of 3 timeframes' | '1 up · 1 down of 2'
        public ?string $favors,   // 'Demand' | 'Supply' | null (mixed favors neither)
    ) {}
}
