<?php

namespace App\Domain\Account\DTOs;

use App\Domain\Account\Enums\TransactionKind;
use Carbon\CarbonImmutable;

/** Money the trader moved in or out. */
final readonly class CapitalFlow
{
    public function __construct(
        public CarbonImmutable $at,     // the trader's timezone
        public TransactionKind $kind,
        public string $amount,          // signed
    ) {}
}
