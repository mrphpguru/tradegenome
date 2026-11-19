<?php

namespace App\Domain\Account\DTOs;

use App\Domain\Account\Enums\TransactionKind;
use App\Domain\Account\Enums\TransactionSource;
use Carbon\CarbonImmutable;

/** A money movement shown in the list: money in / out, and on an account kept by hand every entry. */
final readonly class CapitalFlow
{
    public function __construct(
        public int $id,
        public CarbonImmutable $at,     // the trader's timezone
        public TransactionKind $kind,
        public string $amount,          // signed
        public TransactionSource $source,
        public ?string $note = null,
    ) {}
}
