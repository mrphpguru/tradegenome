<?php

namespace App\Domain\Account\DTOs;

use App\Domain\Account\Enums\TransactionKind;
use Carbon\CarbonImmutable;

/** A money movement the trader types in, on an account they keep by hand. amount is positive; the kind gives the sign, except Trading and Other, which are signed as typed. */
final readonly class ManualEntryData
{
    public function __construct(
        public int $userId,
        public int $accountId,
        public TransactionKind $kind,
        public CarbonImmutable $occurredAt,
        public string $amount,
        public ?string $note = null,
    ) {}
}
