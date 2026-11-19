<?php

namespace App\Domain\Account\Repositories\Eloquent;

use App\Domain\Account\Models\AccountBalanceSnapshot;
use App\Domain\Account\Models\AccountTradeEntry;
use App\Domain\Account\Models\AccountTransaction;
use App\Domain\Account\Models\TradingAccount;
use App\Domain\Account\Repositories\Contracts\AccountRepository;
use Illuminate\Support\Collection;

final class EloquentAccountRepository implements AccountRepository
{
    public function findOrCreateAccount(int $userId, string $broker, string $product, string $currency, string $name,
        ?string $externalId): TradingAccount
    {
        $account = TradingAccount::query()->firstOrCreate(
            ['user_id' => $userId, 'broker' => $broker, 'product' => $product, 'currency' => $currency],
            ['name' => $name, 'external_id' => $externalId],
        );
        if ($externalId !== null && $account->external_id === null) {
            $account->update(['external_id' => $externalId]);
        }

        return $account;
    }

    public function addTransactions(int $userId, array $rows): int
    {
        $added = 0;
        $now = now();
        foreach (array_chunk($rows, 500) as $chunk) {
            $chunk = array_map(fn (array $r) => ['user_id' => $userId, 'created_at' => $now, 'updated_at' => $now] + $r, $chunk);
            $added += AccountTransaction::query()->insertOrIgnore($chunk);
        }

        return $added;
    }

    public function saveSnapshot(int $userId, int $accountId, string $asOfDate, string $balance, string $locked,
        string $available, \DateTimeInterface $readAt): void
    {
        $old = AccountBalanceSnapshot::query()->where('user_id', $userId)->where('trading_account_id', $accountId)
            ->whereDate('as_of_date', $asOfDate)->first();
        if ($old !== null && $old->read_at !== null && $old->read_at->greaterThan($readAt)) {
            return;  // a later read of the same day is already stored
        }
        $values = ['balance' => $balance, 'locked' => $locked, 'available' => $available, 'read_at' => $readAt];
        if ($old !== null) {
            $old->update($values);

            return;
        }
        AccountBalanceSnapshot::query()->create(['user_id' => $userId, 'trading_account_id' => $accountId,
            'as_of_date' => $asOfDate] + $values);
    }

    public function accountsForUser(int $userId): Collection
    {
        return TradingAccount::query()->where('user_id', $userId)->orderBy('id')->get();
    }

    public function findAccountForUser(int $userId, int $accountId): ?TradingAccount
    {
        return TradingAccount::query()->where('user_id', $userId)->whereKey($accountId)->first();
    }

    public function transactionsForAccount(int $userId, int $accountId): Collection
    {
        return AccountTransaction::query()->where('user_id', $userId)->where('trading_account_id', $accountId)
            ->orderBy('occurred_at')->orderBy('id')->get();
    }

    public function latestSnapshot(int $userId, int $accountId): ?AccountBalanceSnapshot
    {
        return AccountBalanceSnapshot::query()->where('user_id', $userId)->where('trading_account_id', $accountId)
            ->orderByDesc('as_of_date')->first();
    }

    public function addTradeEntries(int $userId, array $rows): int
    {
        $added = 0;
        $now = now();
        foreach (array_chunk($rows, 500) as $chunk) {
            $chunk = array_map(fn (array $r) => ['user_id' => $userId, 'created_at' => $now, 'updated_at' => $now] + $r, $chunk);
            $added += AccountTradeEntry::query()->insertOrIgnore($chunk);
        }

        return $added;
    }

    public function tradeEntriesForAccount(int $userId, int $accountId): Collection
    {
        return AccountTradeEntry::query()->where('user_id', $userId)->where('trading_account_id', $accountId)
            ->orderBy('occurred_at')->orderBy('id')->get();
    }

    public function createManualAccount(int $userId, string $name, string $currency): TradingAccount
    {
        return TradingAccount::query()->create(['user_id' => $userId, 'broker' => 'manual',
            'product' => substr(\Illuminate\Support\Str::slug($name), 0, 32) ?: 'account', 'currency' => $currency, 'name' => $name]);
    }

    public function addTransaction(int $userId, int $accountId, array $row): AccountTransaction
    {
        return AccountTransaction::query()->create(['user_id' => $userId, 'trading_account_id' => $accountId] + $row);
    }

    public function findTransactionForUser(int $userId, int $id): ?AccountTransaction
    {
        return AccountTransaction::query()->where('user_id', $userId)->whereKey($id)->first();
    }

    public function deleteTransaction(AccountTransaction $transaction): void
    {
        $transaction->delete();
    }
}
