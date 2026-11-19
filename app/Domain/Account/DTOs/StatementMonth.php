<?php

namespace App\Domain\Account\DTOs;

/** One calendar month (the trader's timezone) of an account. */
final readonly class StatementMonth
{
    public function __construct(
        public string $month,           // Y-m
        public string $label,           // Nov 2026
        public string $opening,
        public string $broughtIn,
        public string $takenOut,        // positive number
        public string $result,          // signed
        public string $closing,
        public ?string $resultPct,      // result as % of (opening + brought in); null when that is not above zero
        public int $entries,            // trading entries in the month
        public ?TradingSplit $split = null,
    ) {}
}
