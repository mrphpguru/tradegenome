<?php

namespace App\Domain\Account\DTOs;

use App\Domain\Account\Enums\TransactionKind;
use Carbon\CarbonImmutable;

/** One wallet entry as the broker reported it, already mapped to a kind; amount is signed (+ in, − out). */
final readonly class BrokerTransactionData
{
    public function __construct(
        public string $currency,
        public CarbonImmutable $occurredAt,
        public TransactionKind $kind,
        public string $amount,
        public string $brokerReason,
        public string $fingerprint,  // the broker row's identity (the broker gives no id); made unique by the service
    ) {}
}
