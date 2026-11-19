<?php

namespace App\Domain\Account\DTOs;

use Carbon\CarbonImmutable;

/** One read of a broker's wallets and their entries, for one user. */
final readonly class BrokerAccountSyncData
{
    /**
     * @param  list<BrokerWalletData>  $wallets
     * @param  list<BrokerTransactionData>  $transactions
     * @param  list<BrokerTradeEntryData>  $tradeEntries  the broker's P&L / fee / funding breakdown
     */
    public function __construct(
        public int $userId,
        public string $broker,
        public string $product,
        public CarbonImmutable $readAt,
        public array $wallets,
        public array $transactions,
        public array $tradeEntries = [],
    ) {}
}
