<?php

namespace App\Domain\Execution\DTOs;

use App\Domain\Execution\Enums\LegKind;
use Carbon\CarbonImmutable;

/** One broker fill of a synced trade (one order, its pieces merged): 36_COINDCX_ACCOUNT_SYNC.md P2. */
final class BrokerFillData
{
    public function __construct(
        public readonly string $orderId,
        public readonly LegKind $kind,
        public readonly string $quantity,
        public readonly string $price,
        public readonly string $fee,
        public readonly CarbonImmutable $executedAt,
    ) {
    }
}
