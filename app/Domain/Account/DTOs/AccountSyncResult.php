<?php

namespace App\Domain\Account\DTOs;

final readonly class AccountSyncResult
{
    public function __construct(
        public int $accounts,
        public int $received,
        public int $added,
        public int $tradeEntriesAdded = 0,
    ) {}

    public function toArray(): array
    {
        return ['accounts' => $this->accounts, 'received' => $this->received, 'added' => $this->added, 'trade_entries_added' => $this->tradeEntriesAdded];
    }
}
