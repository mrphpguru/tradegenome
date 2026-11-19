<?php

namespace App\Domain\Account\DTOs;

use Carbon\CarbonImmutable;

/** The ledger's balance against the balance the broker last reported. */
final readonly class BalanceCheck
{
    public function __construct(
        public string $brokerBalance,
        public string $ledgerBalance,
        public string $difference,      // broker − ledger
        public bool $matches,
        public CarbonImmutable $readAt, // the trader's timezone
    ) {}
}
