<?php

namespace App\Domain\MarketData\DTOs;

/**
 * Transparent weighted bull/bear score (MD-3). `bull` and `bear` are the summed
 * positive / negative weighted contributions (0–100 each, can coexist under
 * conflicting signals); `net` = bull − bear. `drivers` lists every factor's weight,
 * its −1..+1 bullishness, and its signed contribution — nothing is black-box.
 */
final readonly class BullBearScore
{
    /** @param array<int, array{factor: string, weight: int, value: float, contribution: float, note: string}> $drivers */
    public function __construct(
        public int $bull,
        public int $bear,
        public int $net,
        public array $drivers,
        public int $meter = 50,        // 0–100 bias meter (0 = full bear, 50 = neutral, 100 = full bull)
        public string $label = 'Neutral', // Strong Bullish | Bullish | Neutral | Bearish | Strong Bearish
    ) {}

    /** @return array{0: int, 1: string} [meter, label] derived from net (−100..100). */
    public static function verdict(int $net): array
    {
        $meter = (int) round(max(0, min(100, ($net + 100) / 2)));
        $label = match (true) {
            $net >= 50  => 'Strong Bullish',
            $net >= 20  => 'Bullish',
            $net <= -50 => 'Strong Bearish',
            $net <= -20 => 'Bearish',
            default     => 'Neutral',
        };

        return [$meter, $label];
    }
}
