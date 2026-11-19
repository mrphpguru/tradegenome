<?php

namespace App\Domain\Account\DTOs;

use Carbon\CarbonImmutable;

/** One fill or funding payment as the broker broke it down: P&L (signed) and fee (positive), in the wallet's currency. */
final readonly class BrokerTradeEntryData
{
    public function __construct(
        public string $currency,
        public CarbonImmutable $occurredAt,
        public string $pair,
        public string $stage,
        public string $pnl,
        public string $fee,
        public ?string $positionId,
        public string $brokerRef,
    ) {}
}
