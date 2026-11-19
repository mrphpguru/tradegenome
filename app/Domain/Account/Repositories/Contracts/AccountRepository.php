<?php

namespace App\Domain\Account\Repositories\Contracts;

use App\Domain\Account\Models\AccountBalanceSnapshot;
use App\Domain\Account\Models\TradingAccount;
use Illuminate\Support\Collection;

/** The Account context's data access. Every method scopes by user_id. */
interface AccountRepository
{
    public function findOrCreateAccount(int $userId, string $broker, string $product, string $currency, string $name,
        ?string $externalId): TradingAccount;

    /**
     * Inserts the rows whose (user_id, dedup_key) is not stored yet; returns how many were added.
     *
     * @param  list<array<string, mixed>>  $rows  column => value, user_id and trading_account_id included
     */
    public function addTransactions(int $userId, array $rows): int;

    public function saveSnapshot(int $userId, int $accountId, string $asOfDate, string $balance, string $locked,
        string $available, \DateTimeInterface $readAt): void;

    /** @return Collection<int, TradingAccount> */
    public function accountsForUser(int $userId): Collection;

    public function findAccountForUser(int $userId, int $accountId): ?TradingAccount;

    /** @return Collection<int, \App\Domain\Account\Models\AccountTransaction> oldest first */
    public function transactionsForAccount(int $userId, int $accountId): Collection;

    public function latestSnapshot(int $userId, int $accountId): ?AccountBalanceSnapshot;

    /**
     * The broker's P&L / fee / funding rows not stored yet (by broker_ref); returns how many were added.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function addTradeEntries(int $userId, array $rows): int;

    /** @return Collection<int, \App\Domain\Account\Models\AccountTradeEntry> oldest first */
    public function tradeEntriesForAccount(int $userId, int $accountId): Collection;

    public function createManualAccount(int $userId, string $name, string $currency): TradingAccount;

    /** @param array<string, mixed> $row */
    public function addTransaction(int $userId, int $accountId, array $row): \App\Domain\Account\Models\AccountTransaction;

    public function findTransactionForUser(int $userId, int $id): ?\App\Domain\Account\Models\AccountTransaction;

    public function deleteTransaction(\App\Domain\Account\Models\AccountTransaction $transaction): void;
}
