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
    ) {}
}
