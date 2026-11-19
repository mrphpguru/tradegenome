<?php

namespace App\Domain\Account\DTOs;

/** An account from its first entry to now. Amounts are decimal strings in the account's currency. */
final readonly class StatementSummary
{
    public function __construct(
        public string $broughtIn,
        public string $takenOut,        // positive number
        public string $trading,         // signed
        public string $other,           // signed; entries with a broker reason not mapped yet
        public string $result,          // trading + other
        public string $balance,         // brought in − taken out + result
        public ?string $resultPct,      // result as % of brought in; null when nothing was brought in
        public int $tradingEntries,
    ) {}
}
