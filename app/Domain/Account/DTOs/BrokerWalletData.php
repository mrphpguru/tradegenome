<?php

namespace App\Domain\Account\DTOs;

/** One broker wallet as read now: its balance and the broker's id for it. Amounts are decimal strings. */
final readonly class BrokerWalletData
{
    public function __construct(
        public string $currency,
        public string $balance,
        public string $locked = '0',
        public string $available = '0',
        public ?string $externalId = null,
    ) {}
}
